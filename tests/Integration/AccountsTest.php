<?php

/**
 * RebelSAML, a Matomo plugin by Digitalist Open Cloud
 * @license http://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\RebelSAML\tests\Integration;

use Piwik\AuthResult;
use Piwik\Plugins\RebelSAML\Accounts;
use Piwik\Plugins\RebelSAML\Auth;
use Piwik\Plugins\RebelSAML\SystemSettings;
use Piwik\Plugins\UsersManager\API as UsersManagerAPI;
use Piwik\Plugins\UsersManager\Model;

/**
 * @group RebelSAML
 * @group Plugins
 */
class AccountsTest extends SamlTestCase
{
    private const ANNA = ['nameId' => 'f81d4fae', 'email' => 'anna@example.com', 'login' => 'anna'];

    private Accounts $accounts;
    private Model $users;

    public function setUp(): void
    {
        parent::setUp();

        $this->accounts = new Accounts($this->settings);
        $this->users = new Model();
    }

    public function testAPersonWithoutAnAccountGetsOne()
    {
        $this->assertSame('anna', $this->accounts->resolve(self::ANNA));

        $this->assertSame('anna@example.com', $this->users->getUser('anna')['email']);
        $this->assertTrue($this->accounts->isLinked('anna'));
        $this->assertSame([], $this->users->getSitesAccessFromUser('anna'));
    }

    public function testANewAccountHasNoPasswordThatWorks()
    {
        $this->accounts->resolve(self::ANNA);
        $auth = new \Piwik\Plugins\Login\Auth();
        $auth->setLogin('anna');
        $auth->setPassword('(no password)');

        $this->assertSame(AuthResult::FAILURE, $auth->authenticate()->getCode());
    }

    public function testNoAccountIsCreatedWhenThatIsSwitchedOff()
    {
        $this->settings->createAccounts->setValue(false);

        try {
            $this->accounts->resolve(self::ANNA);
            $this->fail('An account was created.');
        } catch (\Exception $e) {
            $this->assertFalse($this->users->userExists('anna'));
        }
    }

    public function testNoAccountIsCreatedWithoutAnEmailAddress()
    {
        $this->expectException(\Exception::class);

        $this->accounts->resolve(['email' => '', 'login' => ''] + self::ANNA);
    }

    public function testAnExistingAccountWithTheSameEmailAddressIsLinked()
    {
        $this->addUser('anna.berg', 'anna@example.com');

        $this->assertSame('anna.berg', $this->accounts->resolve(self::ANNA));
        $this->assertFalse($this->users->userExists('anna'));
    }

    public function testAnExistingAccountWithTheSameUsernameIsLinkedWhenThatIsChosen()
    {
        $this->settings->matchBy->setValue(SystemSettings::MATCH_LOGIN);
        $this->addUser('anna', 'other@example.com');

        $this->assertSame('anna', $this->accounts->resolve(self::ANNA));
        $this->assertSame('other@example.com', $this->users->getUser('anna')['email']);
    }

    public function testAnExistingAccountIsNotTakenOverWhenMatchingIsSwitchedOff()
    {
        $this->settings->matchBy->setValue(SystemSettings::MATCH_NONE);
        $this->addUser('anna.berg', 'anna@example.com');

        try {
            $this->accounts->resolve(self::ANNA);
            $this->fail('The sign-in was accepted.');
        } catch (\Exception $e) {
            $this->assertFalse($this->accounts->isLinked('anna.berg'));
        }
    }

    public function testAnAccountThatIsLinkedIsNotGivenToAnotherPerson()
    {
        $this->accounts->resolve(self::ANNA);

        $this->expectException(\Exception::class);

        $this->accounts->resolve(['nameId' => 'someone-else'] + self::ANNA);
    }

    public function testTheLinkIsKeptWhenTheEmailAddressChanges()
    {
        $this->accounts->resolve(self::ANNA);

        $this->assertSame('anna', $this->accounts->resolve(['email' => 'anna.new@example.com', 'login' => 'anna.new'] + self::ANNA));
        $this->assertFalse($this->users->userExists('anna.new'));
    }

    public function testAnAssertionIsTakenOnlyOnce()
    {
        $this->accounts->useOnce('_assertion1', time() + 300);
        $this->accounts->useOnce('_assertion2', time() + 300);

        $this->expectException(\Exception::class);

        $this->accounts->useOnce('_assertion1', time() + 300);
    }

    public function testTheResolvedAccountIsSignedInWithoutAPassword()
    {
        $this->accounts->resolve(self::ANNA);
        $auth = new Auth();
        $auth->setVerifiedByProvider('anna');

        $result = $auth->authenticate();

        $this->assertSame(AuthResult::SUCCESS, $result->getCode());
        $this->assertSame('anna', $result->getIdentity());
    }

    public function testNobodyIsSignedInWithoutAnAnswerOfTheIdentityProvider()
    {
        $this->accounts->resolve(self::ANNA);
        $auth = new Auth();
        $auth->setLogin('anna');

        $this->assertSame(AuthResult::FAILURE, $auth->authenticate()->getCode());
    }

    public function testAnAccountThatWasDeletedIsNotSignedIn()
    {
        $auth = new Auth();
        $auth->setVerifiedByProvider('nobody');

        $this->assertSame(AuthResult::FAILURE, $auth->authenticate()->getCode());
    }

    private function addUser(string $login, string $email): void
    {
        \Piwik\Access::doAsSuperUser(fn () => UsersManagerAPI::getInstance()->addUser($login, 'a-Password-1234', $email));
    }
}
