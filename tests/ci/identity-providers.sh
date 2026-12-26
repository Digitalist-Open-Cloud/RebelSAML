#!/bin/bash
# Starts the identity providers the UI tests sign in at, for a Matomo that is reached as http://localhost.
set -eu

tests=$(cd "$(dirname "$0")/.." && pwd)
matomo=http://localhost/tests/PHPUnit/proxy/

import=$(mktemp -d)
sed "s#http://nginx/tests/PHPUnit/proxy/#$matomo#g" "$tests/keycloak/realm.json" > "$import/realm.json"
chmod -R a+rX "$import"
docker run -d --name keycloak -p 8080:8080 -v "$import":/opt/keycloak/data/import:ro \
  quay.io/keycloak/keycloak:26.8 start-dev --import-realm

docker run -d --name simplesamlphp -p 8081:80 \
  -e SSP_ENABLE_IDP=true -e SSP_ENABLED_MODULES=exampleauth \
  -e SSP_BASE_URL_PATH=http://localhost:8081/simplesaml/ -e REBELSAML_MATOMO_URL="$matomo" \
  -v "$tests":/rebelsaml:ro -v "$tests/simplesamlphp/start.sh":/opt/simplesaml/run-on-start.sh:ro \
  cirrusid/simplesamlphp:v2.5.3.1.20261023T014150

for _ in $(seq 1 60); do
  if curl -fs -o /dev/null http://localhost:8080/realms/rebelsaml/protocol/saml/descriptor \
    && curl -fs -o /dev/null http://localhost:8081/simplesaml/module.php/saml/idp/metadata; then
    echo "The identity providers are ready."
    exit 0
  fi
  sleep 5
done

docker logs keycloak
docker logs simplesamlphp
echo "::error::An identity provider did not start."
exit 1
