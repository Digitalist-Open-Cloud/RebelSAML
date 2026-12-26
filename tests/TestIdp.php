<?php

/**
 * RebelSAML, a Matomo plugin by Digitalist Open Cloud
 * @license http://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\RebelSAML\tests;

use OneLogin\Saml2\Utils;

/**
 * An identity provider for the tests: answers with what a test asks for, signed with a key of its own.
 */
class TestIdp
{
    public const ENTITY_ID = 'https://idp.example/entity';
    public const SSO_URL = 'https://idp.example/sso';
    public const SLO_URL = 'https://idp.example/slo';

    public string $certificate = '';
    private string $key = '';

    public function __construct()
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        $request = openssl_csr_new(['commonName' => 'RebelSAML test IdP'], $key, ['digest_alg' => 'sha256']);
        openssl_x509_export(openssl_csr_sign($request, null, $key, 1, ['digest_alg' => 'sha256']), $this->certificate);
        openssl_pkey_export($key, $this->key);
    }

    /**
     * @param array{nameId?: string, attributes?: array<string, string|string[]>, requestId?: ?string, audience?: string,
     *     destination?: string, issuer?: string, notOnOrAfter?: int, id?: string, sign?: bool} $with
     */
    public function metadata(): string
    {
        $certificate = preg_replace('/-----[A-Z ]+-----|\s/', '', $this->certificate);

        return '<md:EntityDescriptor xmlns:md="urn:oasis:names:tc:SAML:2.0:metadata" xmlns:ds="http://www.w3.org/2000/09/xmldsig#" entityID="' . self::ENTITY_ID . '">'
            . '<md:IDPSSODescriptor protocolSupportEnumeration="urn:oasis:names:tc:SAML:2.0:protocol">'
            . '<md:KeyDescriptor use="signing"><ds:KeyInfo><ds:X509Data><ds:X509Certificate>' . $certificate . '</ds:X509Certificate></ds:X509Data></ds:KeyInfo></md:KeyDescriptor>'
            . '<md:SingleLogoutService Binding="urn:oasis:names:tc:SAML:2.0:bindings:HTTP-Redirect" Location="' . self::SLO_URL . '"/>'
            . '<md:SingleSignOnService Binding="urn:oasis:names:tc:SAML:2.0:bindings:HTTP-Redirect" Location="' . self::SSO_URL . '"/>'
            . '</md:IDPSSODescriptor></md:EntityDescriptor>';
    }

    /**
     * @return array<string, string> the query of a signed request to end a session, as the identity provider sends it
     */
    public function logoutRequest(string $slsUrl, string $nameId = 'anna@example.com'): array
    {
        $xml = '<samlp:LogoutRequest xmlns:samlp="urn:oasis:names:tc:SAML:2.0:protocol" xmlns:saml="urn:oasis:names:tc:SAML:2.0:assertion"'
            . ' ID="_' . bin2hex(random_bytes(16)) . '" Version="2.0" IssueInstant="' . gmdate('Y-m-d\TH:i:s\Z') . '"'
            . ' Destination="' . htmlspecialchars($slsUrl, ENT_XML1 | ENT_QUOTES) . '">'
            . '<saml:Issuer>' . self::ENTITY_ID . '</saml:Issuer><saml:NameID>' . $nameId . '</saml:NameID></samlp:LogoutRequest>';
        $query = [
            'SAMLRequest' => base64_encode(gzdeflate($xml)),
            'SigAlg' => 'http://www.w3.org/2001/04/xmldsig-more#rsa-sha256',
        ];
        openssl_sign(http_build_query($query, '', '&', PHP_QUERY_RFC1738), $signature, $this->key, OPENSSL_ALGO_SHA256);

        return $query + ['Signature' => base64_encode($signature)];
    }

    public function answer(string $acsUrl, string $spEntityId, array $with = []): string
    {
        $with += [
            'nameId' => 'anna@example.com', 'attributes' => [], 'requestId' => null, 'audience' => $spEntityId,
            'destination' => $acsUrl, 'issuer' => self::ENTITY_ID, 'notOnOrAfter' => time() + 300,
            'id' => '_' . bin2hex(random_bytes(16)), 'sign' => true,
        ];
        $esc = fn (string $value) => htmlspecialchars($value, ENT_XML1 | ENT_QUOTES);
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $until = gmdate('Y-m-d\TH:i:s\Z', $with['notOnOrAfter']);
        $inResponseTo = $with['requestId'] === null ? '' : ' InResponseTo="' . $esc($with['requestId']) . '"';
        $attributes = '';
        foreach ($with['attributes'] as $name => $value) {
            $values = implode('', array_map(fn ($one) => '<saml:AttributeValue>' . $esc($one) . '</saml:AttributeValue>', (array) $value));
            $attributes .= '<saml:Attribute Name="' . $esc($name) . '">' . $values . '</saml:Attribute>';
        }
        if ($attributes !== '') {
            $attributes = "<saml:AttributeStatement>$attributes</saml:AttributeStatement>";
        }

        $xml = '<samlp:Response xmlns:samlp="urn:oasis:names:tc:SAML:2.0:protocol" xmlns:saml="urn:oasis:names:tc:SAML:2.0:assertion"'
            . ' ID="_' . bin2hex(random_bytes(16)) . '" Version="2.0" IssueInstant="' . $now . '" Destination="' . $esc($with['destination']) . '"' . $inResponseTo . '>'
            . '<saml:Issuer>' . $esc($with['issuer']) . '</saml:Issuer>'
            . '<samlp:Status><samlp:StatusCode Value="urn:oasis:names:tc:SAML:2.0:status:Success"/></samlp:Status>'
            . '<saml:Assertion ID="' . $esc($with['id']) . '" Version="2.0" IssueInstant="' . $now . '">'
            . '<saml:Issuer>' . $esc($with['issuer']) . '</saml:Issuer>'
            . '<saml:Subject><saml:NameID Format="urn:oasis:names:tc:SAML:1.1:nameid-format:unspecified">' . $esc($with['nameId']) . '</saml:NameID>'
            . '<saml:SubjectConfirmation Method="urn:oasis:names:tc:SAML:2.0:cm:bearer">'
            . '<saml:SubjectConfirmationData NotOnOrAfter="' . $until . '" Recipient="' . $esc($with['destination']) . '"' . $inResponseTo . '/>'
            . '</saml:SubjectConfirmation></saml:Subject>'
            . '<saml:Conditions NotBefore="' . gmdate('Y-m-d\TH:i:s\Z', time() - 60) . '" NotOnOrAfter="' . $until . '">'
            . '<saml:AudienceRestriction><saml:Audience>' . $esc($with['audience']) . '</saml:Audience></saml:AudienceRestriction></saml:Conditions>'
            . '<saml:AuthnStatement AuthnInstant="' . $now . '" SessionIndex="_session">'
            . '<saml:AuthnContext><saml:AuthnContextClassRef>urn:oasis:names:tc:SAML:2.0:ac:classes:Password</saml:AuthnContextClassRef></saml:AuthnContext>'
            . '</saml:AuthnStatement>' . $attributes . '</saml:Assertion></samlp:Response>';

        return base64_encode($with['sign'] ? Utils::addSign($xml, $this->key, $this->certificate) : $xml);
    }
}
