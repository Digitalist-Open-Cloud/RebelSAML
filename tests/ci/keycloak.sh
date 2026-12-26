#!/bin/bash
# Starts a Keycloak with the realm of the tests, for a Matomo that is reached as http://localhost.
set -eu

import=$(mktemp -d)
sed 's#http://nginx/#http://localhost/#g' "$(dirname "$0")/../keycloak/realm.json" > "$import/realm.json"
chmod -R a+rX "$import"

docker run -d --name keycloak -p 8080:8080 -v "$import":/opt/keycloak/data/import:ro \
  quay.io/keycloak/keycloak:26.8 start-dev --import-realm

for _ in $(seq 1 60); do
  if curl -fs -o /dev/null http://localhost:8080/realms/rebelsaml/protocol/saml/descriptor; then
    echo "Keycloak is ready."
    exit 0
  fi
  sleep 5
done

docker logs keycloak
echo "::error::Keycloak did not start."
exit 1
