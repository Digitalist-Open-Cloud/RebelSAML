<?php

/**
 * RebelSAML, a Matomo plugin by Digitalist Open Cloud
 * @license http://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\RebelSAML\tests\Integration;

use Piwik\Plugins\RebelSAML\BrowserBinding;
use Piwik\Plugins\RebelSAML\tests\TestIdp;

/**
 * @group RebelSAML
 * @group Plugins
 */
class SsoTest extends SamlTestCase
{
    public function testAValidAnswerTellsWhoSignedIn()
    {
        $identity = $this->sso->read($this->answer(), null);

        $this->assertSame('anna@example.com', $identity['nameId']);
        $this->assertSame('anna@example.com', $identity['email']);
        $this->assertSame('anna@example.com', $identity['login']);
        $this->assertNotSame('', $identity['assertion']);
    }

    public function testEmailAndUsernameAreTakenFromTheAttributesThatAreSet()
    {
        $this->settings->emailAttribute->setValue('mail');
        $this->settings->loginAttribute->setValue('uid');

        $identity = $this->sso->read($this->answer(['nameId' => 'f81d4fae', 'attributes' => ['mail' => 'anna@example.com', 'uid' => 'anna']]), null);

        $this->assertSame('f81d4fae', $identity['nameId']);
        $this->assertSame('anna@example.com', $identity['email']);
        $this->assertSame('anna', $identity['login']);
    }

    public function testTheGroupsAreTakenFromTheirAttribute()
    {
        $answer = $this->answer(['attributes' => ['groups' => ['Marketing', 'Web Analytics'], 'memberOf' => 'Sales']]);
        $this->assertSame(['Marketing', 'Web Analytics'], $this->sso->read($answer, null)['groups']);

        $this->settings->groupsAttribute->setValue('memberOf');
        $this->assertSame(['Sales'], $this->sso->read($this->answer(['attributes' => ['memberOf' => 'Sales']]), null)['groups']);

        $this->assertSame([], $this->sso->read($this->answer(), null)['groups']);
    }

    public function testANameIdThatIsNoEmailAddressGivesNoEmail()
    {
        $this->assertSame('', $this->sso->read($this->answer(['nameId' => 'f81d4fae']), null)['email']);
    }

    /**
     * @dataProvider getAnswersToRefuse
     */
    public function testAnAnswerIsRefusedWhen(array $with, ?string $requestId = null)
    {
        $this->expectException(\Exception::class);

        $this->sso->read($this->answer($with), $requestId);
    }

    public function getAnswersToRefuse(): array
    {
        return [
            'it is not signed' => [['sign' => false]],
            'it is meant for another service' => [['audience' => 'https://other.example/']],
            'it was sent to another address' => [['destination' => 'https://other.example/index.php?module=RebelSAML&action=acs']],
            'it comes from another identity provider' => [['issuer' => 'https://other-idp.example/entity']],
            'it has expired' => [['notOnOrAfter' => time() - 3600]],
            'it answers another request' => [['requestId' => 'ONELOGIN_other'], 'ONELOGIN_mine'],
            'it answers no request, and one was made' => [[], 'ONELOGIN_mine'],
            'it answers a request, and none was made' => [['requestId' => 'ONELOGIN_other']],
        ];
    }

    public function testAnAnswerToTheRequestThatWasMadeIsAccepted()
    {
        $identity = $this->sso->read($this->answer(['requestId' => 'ONELOGIN_mine']), 'ONELOGIN_mine');

        $this->assertSame('anna@example.com', $identity['nameId']);
    }

    public function testWithoutTheBindingAnAnswerToAnyRequestIsAccepted()
    {
        $this->settings->bindToBrowser->setValue(false);

        $identity = $this->sso->read($this->answer(['requestId' => 'ONELOGIN_mine']), null);

        $this->assertSame('anna@example.com', $identity['nameId']);
    }

    public function testAnAnswerSignedWithAnotherKeyIsRefused()
    {
        $this->expectException(\Exception::class);

        $this->sso->read($this->answer([], new TestIdp()), null);
    }

    public function testAnAnswerThatWasChangedAfterSigningIsRefused()
    {
        $changed = base64_encode(str_replace('anna@example.com', 'root@example.com', base64_decode($this->answer())));

        $this->expectException(\Exception::class);

        $this->sso->read($changed, null);
    }

    public function testARequestSendsTheBrowserToTheIdentityProvider()
    {
        $request = $this->sso->request();

        $this->assertStringStartsWith(TestIdp::SSO_URL . '?SAMLRequest=', $request['url']);
        $this->assertNotSame('', $request['id']);
    }

    public function testTheMetadataNamesWhereAnswersAreTaken()
    {
        $this->assertStringContainsString(htmlspecialchars($this->sso->url('acs')), $this->sso->metadata());
    }

    public function testItIsNotConfiguredWithoutACertificate()
    {
        $this->assertTrue($this->sso->isConfigured());

        $this->settings->idpCertificate->setValue('');

        $this->assertFalse($this->sso->isConfigured());
    }

    public function testACertificateThatCannotBeReadIsNotSaved()
    {
        $this->expectException(\Exception::class);

        $this->settings->idpCertificate->setValue('not a certificate');
    }

    public function testTheBrowserGivesBackTheRequestItWasGiven()
    {
        $this->assertSame('ONELOGIN_mine', BrowserBinding::unpack(BrowserBinding::pack('ONELOGIN_mine', time() + 60)));
    }

    public function testARequestTheBrowserMadeUpOrKeptTooLongIsNotTaken()
    {
        $cookie = BrowserBinding::pack('ONELOGIN_mine', time() + 60);

        $this->assertSame('', BrowserBinding::unpack(str_replace('ONELOGIN_mine', 'ONELOGIN_other', $cookie)));
        $this->assertSame('', BrowserBinding::unpack(BrowserBinding::pack('ONELOGIN_mine', time() - 1)));
        $this->assertSame('', BrowserBinding::unpack(''));
    }
}
