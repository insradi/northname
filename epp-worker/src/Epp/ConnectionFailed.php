<?php

namespace Northname\EppWorker\Epp;

use RuntimeException;

/**
 * The TCP/TLS connection to the EPP server failed or broke. Always worth trying again later.
 */
final class ConnectionFailed extends RuntimeException {}
