#!/bin/bash
# Makes the SimpleSAMLphp of the image the identity provider of the tests, served over plain HTTP.
set -eu

ssp=/var/simplesamlphp
cp /rebelsaml/simplesamlphp/authsources.php /rebelsaml/simplesamlphp/config-override.php "$ssp/config/"
cp /rebelsaml/simplesamlphp/saml20-idp-hosted.php /rebelsaml/simplesamlphp/saml20-sp-remote.php "$ssp/metadata/"
openssl req -x509 -newkey rsa:3072 -nodes -days 3650 -subj "/CN=SimpleSAMLphp of the tests" \
  -keyout "$ssp/cert/idp.pem" -out "$ssp/cert/idp.crt" 2>/dev/null
chown www-data "$ssp/cert/idp.pem"

cat > /etc/apache2/conf-enabled/rebelsaml.conf <<'CONF'
Alias /simplesaml /var/simplesamlphp/public
<Directory /var/simplesamlphp/public>
    Require all granted
</Directory>
CONF
