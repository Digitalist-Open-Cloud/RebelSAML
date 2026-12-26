<?php

/**
 * RebelSAML, a Matomo plugin by Digitalist Open Cloud
 * @license http://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\RebelSAML\tests\Integration;

use Piwik\Plugins\RebelSAML\Accounts;
use Piwik\Plugins\RebelSAML\BrowserBinding;
use Piwik\Plugins\RebelSAML\Controller;
use Piwik\Plugins\RebelSAML\Permissions;
use Piwik\Plugins\RebelSAML\Refusals;
use Piwik\Plugins\RebelSAML\TestRun;
use Piwik\Plugins\UsersManager\Model;
use Piwik\Tests\Framework\Fixture;

/**
 * @group RebelSAML
 * @group Plugins
 */
class ReceiveTest extends SamlTestCase
{
    public function setUp(): void
    {
        parent::setUp();

        Fixture::loadAllTranslations();
        $this->settings->bindToBrowser->setValue(false);
        $this->settings->save();
        (new Permissions($this->settings, [['group' => 'Marketing', 'sites' => [1], 'role' => 'write']]))->save();
        $_SERVER['REQUEST_METHOD'] = 'POST';
    }

    public function tearDown(): void
    {
        $_POST = $_COOKIE = [];
        unset($_SERVER['REQUEST_METHOD']);

        parent::tearDown();
    }

    public function testAnAnswerLinksTheAccountAndGivesTheAccessOfItsGroups()
    {
        $outcome = $this->receive(['attributes' => ['groups' => 'Marketing']]);

        $this->assertSame('', $outcome['test']);
        $this->assertSame('anna@example.com', $outcome['login']);
        $this->assertSame('anna@example.com', $outcome['session']['nameId']);
        $this->assertSame([['site' => '1', 'access' => 'write']], array_map(
            fn ($row) => ['site' => (string) $row['site'], 'access' => $row['access']],
            (new Model())->getSitesAccessFromUser('anna@example.com')
        ));
    }

    public function testARefusedSignInTellsTheVisitorNothingAndTheAdministratorWhy()
    {
        try {
            $this->receive(['audience' => 'https://elsewhere.example']);
            $this->fail('The answer was taken.');
        } catch (\Exception $e) {
            $this->assertStringStartsWith('The sign-in could not be completed.', $e->getMessage());
            $this->assertStringNotContainsString('audience', $e->getMessage());
        }

        $this->assertStringContainsString('Invalid audience', Refusals::recent()[0]['reason']);
        $this->assertSame([], (new Accounts($this->settings))->all());
    }

    public function testAnAnswerIsRefusedWithoutTheRequestOfTheBrowser()
    {
        $this->settings->bindToBrowser->setValue(true);
        $this->settings->save();

        try {
            $this->receive();
            $this->fail('The answer was taken.');
        } catch (\Exception $e) {
            $this->assertStringContainsString('no login request of its own', Refusals::recent()[0]['reason']);
        }

        $_COOKIE[BrowserBinding::COOKIE] = BrowserBinding::pack('_request1', time() + 60);
        $this->assertSame('anna@example.com', $this->receive(['requestId' => '_request1'])['login']);
    }

    public function testATestSignsNobodyInAndChangesNothing()
    {
        $relayState = TestRun::start();

        $outcome = $this->receive(['attributes' => ['groups' => ['Marketing', 'Sales']]], $relayState);

        $this->assertSame(TestRun::token($relayState), $outcome['test']);
        $this->assertSame('', $outcome['login']);
        $this->assertSame([], (new Accounts($this->settings))->all());
        $this->assertFalse((new Model())->userExists('anna@example.com'));
        $result = TestRun::take($outcome['test']);
        $this->assertSame(['login' => 'anna@example.com', 'how' => Accounts::CREATED], $result['account']);
        $this->assertSame(['Marketing', 'Sales'], $result['groups']);
        $this->assertSame(['1' => ['role' => 'write', 'origin' => 'Marketing']], $result['access']['sites']);
    }

    public function testATestTellsWhyASignInWouldBeRefused()
    {
        $relayState = TestRun::start();

        $outcome = $this->receive(['issuer' => 'https://other-idp.example'], $relayState);

        $this->assertStringContainsString('Invalid issuer', TestRun::take($outcome['test'])['error']);
        $this->assertSame([], Refusals::recent());
    }

    public function testARelayStateSomeoneMadeUpIsAnOrdinarySignIn()
    {
        $outcome = $this->receive([], 'rebelsaml-test.9999999999.abc.def');

        $this->assertSame('', $outcome['test']);
        $this->assertSame('anna@example.com', $outcome['login']);
    }

    private function receive(array $with = [], string $relayState = ''): array
    {
        $_POST = ['SAMLResponse' => $this->answer($with), 'RelayState' => $relayState];
        $controller = new class extends Controller {
            public function receiveNow(): array
            {
                return $this->receive();
            }
        };

        return $controller->receiveNow();
    }
}
