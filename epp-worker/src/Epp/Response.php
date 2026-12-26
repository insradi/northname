<?php

namespace Northname\EppWorker\Epp;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMXPath;

/**
 * An EPP answer: the result code and message, and XPath access to resData. Parsed without network access and without
 * external entities.
 */
final class Response
{
    private function __construct(private readonly DOMXPath $xpath) {}

    /**
     * @throws ConnectionFailed When the answer isn't EPP XML: the stream can't be trusted any more
     */
    public static function parse(string $xml): self
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);

        try {
            $loaded = $xml !== '' && $document->loadXML($xml, LIBXML_NONET | LIBXML_NOCDATA);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        if (! $loaded || $document->documentElement?->namespaceURI !== Xml::NS_EPP) {
            throw new ConnectionFailed('The EPP server sent something that is not EPP XML.');
        }

        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('epp', Xml::NS_EPP);
        $xpath->registerNamespace('domain', Xml::NS_DOMAIN);
        $xpath->registerNamespace('contact', Xml::NS_CONTACT);
        $xpath->registerNamespace('host', Xml::NS_HOST);
        $xpath->registerNamespace('secDNS', Xml::NS_SECDNS);

        return new self($xpath);
    }

    public function isGreeting(): bool
    {
        return $this->first('/epp:epp/epp:greeting') !== null;
    }

    public function code(): int
    {
        $result = $this->first('/epp:epp/epp:response/epp:result');

        return $result instanceof DOMElement ? (int) $result->getAttribute('code') : 0;
    }

    public function message(): string
    {
        $message = trim($this->text('/epp:epp/epp:response/epp:result/epp:msg'));
        $reason = trim($this->text('/epp:epp/epp:response/epp:result/epp:extValue/epp:reason'));

        return $reason === '' ? $message : "{$message} ({$reason})";
    }

    public function succeeded(): bool
    {
        return $this->code() >= 1000 && $this->code() < 2000;
    }

    public function text(string $expression, ?DOMNode $context = null): string
    {
        $node = $this->first($expression, $context);

        return $node === null ? '' : (string) $node->textContent;
    }

    public function first(string $expression, ?DOMNode $context = null): ?DOMNode
    {
        $nodes = $this->xpath->query($expression, $context);

        return $nodes === false ? null : $nodes->item(0);
    }

    /**
     * @return list<DOMElement>
     */
    public function all(string $expression, ?DOMNode $context = null): array
    {
        $nodes = $this->xpath->query($expression, $context);
        $elements = [];

        foreach ($nodes === false ? [] : $nodes as $node) {
            if ($node instanceof DOMElement) {
                $elements[] = $node;
            }
        }

        return $elements;
    }
}
