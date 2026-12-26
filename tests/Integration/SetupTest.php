<?php

/**
 * RebelSAML, a Matomo plugin by Digitalist Open Cloud
 * @license http://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\RebelSAML\tests\Integration;

use Piwik\Plugins\RebelSAML\Accounts;
use Piwik\Plugins\RebelSAML\API;
use Piwik\Plugins\RebelSAML\Idp;
use Piwik\Plugins\RebelSAML\Refusals;
use Piwik\Plugins\RebelSAML\SpCertificate;
use Piwik\Plugins\RebelSAML\Sso;
use Piwik\Plugins\RebelSAML\SystemSettings;
use Piwik\Plugins\RebelSAML\TestRun;
use Piwik\Plugins\RebelSAML\tests\TestIdp;
use Piwik\Tests\Framework\Fixture;
use Piwik\Tests\Framework\Mock\FakeAccess;

/**
 * @group RebelSAML
 * @group Plugins
 */
class SetupTest extends SamlTestCase
{
    public function setUp(): void
    {
        parent::setUp();

        Fixture::loadAllTranslations();
    }

    public function testTheIdentityProviderIsTakenFromItsMetadata()
    {
        $settings = new SystemSettings();
        $settings->idpEntityId->setValue('');
        $settings->idpCertificate->setValue('');
        $settings->save();

        API::getInstance()->saveIdpMetadata('', self::$idp->metadata());

        $saved = new SystemSettings();
        $this->assertSame(TestIdp::ENTITY_ID, $saved->idpEntityId->getValue());
        $this->assertSame(TestIdp::SSO_URL, $saved->idpSsoUrl->getValue());
        $sso = new Sso($saved);
        $this->assertSame('anna@example.com', $sso->read($this->answer(), null)['nameId']);
    }

    /**
     * @dataProvider getMetadataToRefuse
     */
    public function testMetadataIsRefusedWhen(string $xml)
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('The metadata could not be read');

        Idp::fromXml($xml);
    }

    public function getMetadataToRefuse(): array
    {
        return [
            'it is no XML' => ['not xml'],
            'it is empty' => [''],
            'it describes no identity provider' => ['<md:EntityDescriptor xmlns:md="urn:oasis:names:tc:SAML:2.0:metadata" entityID="x"/>'],
        ];
    }

    public function testAMetadataAddressMustBeAWebAddress()
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('must start with');

        API::getInstance()->saveIdpMetadata('file:///etc/hostname');
    }

    public function testAnAnswerSignedWithEitherOfTwoCertificatesIsAccepted()
    {
        $second = new TestIdp();
        $this->settings->idpCertificate->setValue(self::$idp->certificate . "\n" . $second->certificate);

        $this->assertSame('anna@example.com', $this->sso->read($this->answer(), null)['nameId']);
        $this->assertSame('anna@example.com', $this->sso->read($this->answer([], $second), null)['nameId']);
    }

    public function testRequestsAreSignedOnceMatomoHasACertificate()
    {
        $this->assertStringNotContainsString('Signature=', $this->sso->request()['url']);
        $this->assertNull(SpCertificate::get());

        API::getInstance()->generateSpCertificate();

        $this->assertStringContainsString('Signature=', $this->sso->request()['url']);
        $this->assertStringContainsString('X509Certificate', $this->sso->metadata());
        $this->assertGreaterThan(time() + 365 * 86400, SpCertificate::expires(SpCertificate::get()['certificate']));
    }

    public function testAnOwnCertificateNeedsItsOwnKey()
    {
        API::getInstance()->generateSpCertificate();
        $first = SpCertificate::get();
        API::getInstance()->generateSpCertificate();
        $second = SpCertificate::get();

        API::getInstance()->setSpCertificate($first['certificate'], $first['key']);
        $this->assertSame($first, SpCertificate::get());

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('the key does not belong to it');
        API::getInstance()->setSpCertificate($first['certificate'], $second['key']);
    }

    public function testOnlyTheLatestRefusalsAreKept()
    {
        for ($i = 1; $i <= 105; $i++) {
            Refusals::add('anna', "reason $i");
        }

        $this->assertSame('reason 105', Refusals::recent()[0]['reason']);
        $this->assertCount(100, Refusals::recent(1000));
    }

    public function testATestIsOnlyKnownByTheRelayStateMatomoMade()
    {
        $relayState = TestRun::start();
        $token = TestRun::token($relayState);

        $this->assertNotSame('', $token);
        $this->assertSame('', TestRun::token($this->sso->url('acs')));
        $this->assertSame('', TestRun::token(substr($relayState, 0, -1) . (substr($relayState, -1) === 'a' ? 'b' : 'a')));
        $parts = explode('.', $relayState);
        $parts[1] = (string) (time() - 1);
        $this->assertSame('', TestRun::token(implode('.', $parts)));
    }

    public function testAResultOfATestIsShownOnce()
    {
        $token = TestRun::token(TestRun::start());
        TestRun::store($token, ['nameId' => 'anna']);

        $this->assertSame(['nameId' => 'anna'], TestRun::take($token));
        $this->assertNull(TestRun::take($token));
        $this->assertNull(TestRun::take('%'));
    }

    public function testFindingAnAccountChangesNothing()
    {
        $accounts = new Accounts($this->settings);
        $anna = ['nameId' => 'f81d4fae', 'email' => 'anna@example.com', 'login' => 'anna'];

        $this->assertSame(['login' => 'anna', 'how' => Accounts::CREATED], $accounts->find($anna));
        $this->assertSame([], $accounts->all());

        $accounts->resolve($anna);
        $this->assertSame(['login' => 'anna', 'how' => Accounts::LINKED], $accounts->find($anna));
    }

    /**
     * @dataProvider getApiCalls
     */
    public function testOnlyASuperUserMayCall(string $method, array $arguments)
    {
        FakeAccess::clearAccess(false, [1, 2]);
        FakeAccess::$identity = 'siteadmin';

        $this->expectException(\Piwik\NoAccessException::class);

        API::getInstance()->$method(...$arguments);
    }

    public function getApiCalls(): array
    {
        return [
            ['saveIdpMetadata', ['', '<xml/>']],
            ['generateSpCertificate', []],
            ['setSpCertificate', ['certificate', 'key']],
        ];
    }

    public function provideContainerConfig()
    {
        return ['Piwik\Access' => new FakeAccess()];
    }
}
