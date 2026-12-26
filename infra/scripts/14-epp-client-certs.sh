#!/bin/bash
# 14-epp-client-certs.sh — node only. Client certificates for Traficom's EPP interface.
#
# Traficom authorises every EPP request by the account AND a TLS client certificate saved on that account
# (EPP_interface.pdf, 2.1). The private key is made here, on node, and never leaves it (Katakri separation):
# only the public certificate is uploaded to the EPP account in Traficom's registrar portal.
#
# One key and certificate per environment, because the test and production EPP accounts are separate:
#   /etc/northname/epp/test/client.key        0600, never copied anywhere
#   /etc/northname/epp/test/client.crt        public: upload to the TEST EPP account
#   /etc/northname/epp/production/...          the same for the PRODUCTION account
#
# Idempotent: an existing key is never replaced (that would break the certificate Traficom already holds).
# To rotate one on purpose, move its directory aside first and upload the new certificate before the old
# one expires. The worker (P25, 08-epp-worker.sh) takes over ownership of these files for its `epp` user.
set -euo pipefail

. /etc/northname/hosts.conf 2>/dev/null || { echo "Run this with ./northname run: it tells the host its role" >&2; exit 1; }
[ "$ROLE" = node ] || { echo "This script is for node, and this host is $ROLE" >&2; exit 1; }

BASE=/etc/northname/epp
DAYS=730

install -d -m 0755 /etc/northname
install -d -m 0700 "$BASE"

for env in test production; do
    dir="$BASE/$env"
    install -d -m 0700 "$dir"

    if [[ -f "$dir/client.key" ]]; then
        echo "== $env: key already exists, keeping it"
    else
        echo "== $env: creating a new RSA 4096 key and a self-signed certificate valid $DAYS days"
        umask 077
        openssl req -x509 -newkey rsa:4096 -sha256 -nodes \
            -keyout "$dir/client.key" \
            -out "$dir/client.crt" \
            -days "$DAYS" \
            -subj "/CN=Northname EPP $env/O=Northname/C=FI" \
            -addext "keyUsage=critical,digitalSignature,keyEncipherment" \
            -addext "extendedKeyUsage=clientAuth" 2>/dev/null
        umask 022
    fi

    chmod 0600 "$dir/client.key"
    chmod 0644 "$dir/client.crt"

    # The key and certificate must belong together, or Traficom's TLS handshake fails in a confusing way.
    if [[ "$(openssl x509 -in "$dir/client.crt" -noout -pubkey | sha256sum)" != "$(openssl pkey -in "$dir/client.key" -pubout | sha256sum)" ]]; then
        echo "!! $env: the certificate does not match the key" >&2
        exit 1
    fi

    echo "   subject:     $(openssl x509 -in "$dir/client.crt" -noout -subject | sed 's/^subject=//')"
    echo "   valid until: $(openssl x509 -in "$dir/client.crt" -noout -enddate | sed 's/^notAfter=//')"
    echo "   sha256:      $(openssl x509 -in "$dir/client.crt" -noout -fingerprint -sha256 | sed 's/^.*=//')"
done

echo
echo "Private keys: $(stat -c '%a %U' "$BASE"/test/client.key) (test), $(stat -c '%a %U' "$BASE"/production/client.key) (production). Not printed, never copied."
