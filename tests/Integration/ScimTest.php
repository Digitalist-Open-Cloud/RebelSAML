<?php

/**
 * RebelSAML, a Matomo plugin by Digitalist Open Cloud
 * @license http://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

namespace Piwik\Plugins\RebelSAML\tests\Integration;

use Piwik\Access;
use Piwik\Piwik;
use Piwik\Plugins\RebelSAML\Accounts;
use Piwik\Plugins\RebelSAML\API;
use Piwik\Plugins\RebelSAML\Permissions;
use Piwik\Plugins\RebelSAML\Scim;
use Piwik\Plugins\UsersManager\Model;
use Piwik\Tests\Framework\Fixture;

/**
 * @group RebelSAML
 * @group Plugins
 */
class ScimTest extends SamlTestCase
{
    private const PATCH = 'urn:ietf:params:scim:api:messages:2.0:PatchOp';

    private Scim $scim;
    private Model $users;

    protected static function configureFixture($fixture)
    {
        parent::configureFixture($fixture);

        $fixture->createSuperUser = true;
    }

    public function setUp(): void
    {
        parent::setUp();

        Fixture::loadAllTranslations();
        $this->settings->save();
        $this->scim = new Scim($this->settings);
        $this->users = new Model();
        (new Permissions($this->settings, [
            ['group' => 'Marketing', 'sites' => [1], 'role' => 'write'],
            ['group' => 'Platform-Owners', 'sites' => [], 'role' => 'superuser'],
        ]))->save();
    }

    public function testOnlyTheTokenThatWasMadeIsTaken()
    {
        $this->assertFalse(Scim::isToken(''));
        $first = Scim::newToken();
        $this->assertTrue(Scim::isToken($first));
        $this->assertFalse(Scim::isToken($first . 'a'));

        $second = Scim::newToken();
        $this->assertFalse(Scim::isToken($first));
        $this->assertTrue(Scim::isToken($second));

        Scim::revokeToken();
        $this->assertFalse(Scim::isToken($second));
        $this->assertFalse(Scim::isToken(''));
    }

    public function testAnAccountIsMadeWithoutAPassword()
    {
        [$status, $user] = $this->createAnna();

        $this->assertSame(201, $status);
        $this->assertSame('anna', $user['id']);
        $this->assertTrue($user['active']);
        $this->assertSame('ext-1', $user['externalId']);
        $this->assertSame([['value' => 'anna@example.com', 'primary' => true]], $user['emails']);
        $this->assertFalse(password_verify(md5('(no password)'), $this->users->getUser('anna')['password']));
    }

    public function testAnAccountThatExistsIsNotMadeAgain()
    {
        $this->createAnna();

        $this->assertSame(409, $this->createAnna()[0]);
        $this->assertSame(409, $this->request('POST', '/Users', ['userName' => 'other', 'emails' => [['value' => 'anna@example.com']]])[0]);
        $this->assertSame(400, $this->request('POST', '/Users', ['userName' => 'nomail'])[0]);
    }

    public function testAccountsAreFoundByUsername()
    {
        $this->createAnna();

        [, $found] = $this->request('GET', '/Users', [], ['filter' => 'userName eq "ANNA"']);
        $this->assertSame(1, $found['totalResults']);
        $this->assertSame('anna', $found['Resources'][0]['userName']);

        $this->assertSame(0, $this->request('GET', '/Users', [], ['filter' => 'userName eq "nobody"'])[1]['totalResults']);
        $this->assertSame(1, $this->request('GET', '/Users', [], ['filter' => 'externalId eq "ext-1"'])[1]['totalResults']);
        $this->assertSame(400, $this->request('GET', '/Users', [], ['filter' => 'emails co "example"'])[0]);
        $this->assertSame(404, $this->request('GET', '/Users/nobody')[0]);
        $this->assertSame(404, $this->request('GET', '/Users/anonymous')[0]);
    }

    public function testAListComesInPages()
    {
        $this->createAnna();

        [, $page] = $this->request('GET', '/Users', [], ['startIndex' => '2', 'count' => '1']);

        $this->assertSame(2, $page['totalResults']);
        $this->assertSame(2, $page['startIndex']);
        $this->assertCount(1, $page['Resources']);
    }

    /**
     * @dataProvider getDeactivations
     */
    public function testADeactivatedAccountCannotSignInAndItsTokensAreGone(string $method, ?array $body)
    {
        $this->createAnna();
        $this->users->addTokenAuth('anna', 'a-token-hash', 'app', '2024-01-01 00:00:00');
        (new Accounts($this->settings))->resolve(['nameId' => 'f81d4fae', 'email' => 'anna@example.com', 'login' => 'anna']);

        [$status] = $this->request($method, '/Users/anna', $body);

        $this->assertContains($status, [200, 204]);
        $this->assertFalse($this->request('GET', '/Users/anna')[1]['active']);
        $this->assertSame([], $this->users->getAllNonSystemTokensForLogin('anna'));
        $this->assertNotEmpty($this->users->getUser('anna')['ts_sessions_invalidated']);
        $parameters = ['userLogin' => 'anna'];
        $ways = [
            'Wrong username and/or password.' => fn () => Piwik::postEvent('Login.authenticate', ['anna']),
            'The current password you entered is not correct.' => fn () => Piwik::postEvent('API.UsersManager.createAppSpecificTokenAuth', [&$parameters]),
            'This account is deactivated.' => fn () => (new Accounts($this->settings))->find(['nameId' => 'f81d4fae', 'email' => 'anna@example.com', 'login' => 'anna']),
        ];
        foreach ($ways as $refusal => $signIn) {
            try {
                $signIn();
                $this->fail('The account could sign in.');
            } catch (\Exception $e) {
                $this->assertSame($refusal, $e->getMessage());
            }
        }
    }

    public function getDeactivations(): array
    {
        return [
            'as Entra ID asks for it' => ['PATCH', ['schemas' => [self::PATCH], 'Operations' => [['op' => 'Replace', 'path' => 'active', 'value' => 'False']]]],
            'as Okta asks for it' => ['PATCH', ['schemas' => [self::PATCH], 'Operations' => [['op' => 'replace', 'value' => ['active' => false]]]]],
            'by replacing the account' => ['PUT', ['userName' => 'anna', 'active' => false, 'emails' => [['value' => 'anna@example.com']]]],
            'by deleting the account' => ['DELETE', null],
        ];
    }

    public function testAnAccountIsReactivatedBySCIMOrByASuperUser()
    {
        $this->createAnna();
        $this->request('DELETE', '/Users/anna');

        $this->request('PATCH', '/Users/anna', ['Operations' => [['op' => 'replace', 'path' => 'active', 'value' => true]]]);
        $this->assertTrue($this->request('GET', '/Users/anna')[1]['active']);

        $this->request('DELETE', '/Users/anna');
        Access::doAsSuperUser(fn () => API::getInstance()->reactivateAccount('anna'));
        $this->assertTrue($this->request('GET', '/Users/anna')[1]['active']);
    }

    public function testADeactivatedAccountStaysDeactivatedWhenItIsUnlinked()
    {
        $this->createAnna();
        $accounts = new Accounts($this->settings);
        $accounts->resolve(['nameId' => 'f81d4fae', 'email' => 'anna@example.com', 'login' => 'anna']);
        $this->request('DELETE', '/Users/anna');

        $accounts->unlink('anna');

        $this->assertFalse($accounts->isActive('anna'));
    }

    public function testTheLastSuperUserIsNotDeactivated()
    {
        [$status, $error] = $this->request('DELETE', '/Users/' . Fixture::ADMIN_USER_LOGIN);

        $this->assertSame(400, $status);
        $this->assertSame('The last super user cannot be deactivated.', $error['detail']);
        $this->assertTrue((new Accounts($this->settings))->isActive(Fixture::ADMIN_USER_LOGIN));
    }

    public function testTheEmailAddressIsChangedButNotTheUsername()
    {
        $this->createAnna();

        $this->request('PATCH', '/Users/anna', ['Operations' => [['op' => 'replace', 'path' => 'emails[type eq "work"].value', 'value' => 'anna@new.example']]]);
        $this->assertSame('anna@new.example', $this->users->getUser('anna')['email']);

        $this->assertSame(400, $this->request('PATCH', '/Users/anna', ['Operations' => [['op' => 'replace', 'path' => 'emails', 'value' => [['value' => 'not an address']]]]])[0]);
        $this->assertSame(400, $this->request('PATCH', '/Users/anna', ['Operations' => [['op' => 'replace', 'path' => 'userName', 'value' => 'hanna']]])[0]);
        $this->assertSame('anna@new.example', $this->users->getUser('anna')['email']);
    }

    public function testMembersOfAGroupGetItsAccessAtOnce()
    {
        $this->createAnna();

        [$status, $group] = $this->request('POST', '/Groups', ['displayName' => 'Marketing', 'members' => [['value' => 'anna'], ['value' => 'nobody']]]);

        $this->assertSame(201, $status);
        $this->assertSame([['value' => 'anna', 'display' => 'anna']], $group['members']);
        $this->assertSame([1 => 'write'], $this->access('anna'));
        $this->assertSame([['display' => 'Marketing']], $this->request('GET', '/Users/anna')[1]['groups']);
        $this->assertSame(409, $this->request('POST', '/Groups', ['displayName' => 'Marketing'])[0]);
    }

    /**
     * @dataProvider getRemovals
     */
    public function testAccessGoesWhenSomeoneLeavesAGroup(string $method, ?array $body)
    {
        $this->createAnna();
        [, $group] = $this->request('POST', '/Groups', ['displayName' => 'Marketing', 'members' => [['value' => 'anna']]]);

        $this->request($method, '/Groups/' . $group['id'], $body);

        $this->assertSame([], $this->access('anna'));
    }

    public function getRemovals(): array
    {
        return [
            'as Entra ID asks for it' => ['PATCH', ['Operations' => [['op' => 'Remove', 'path' => 'members', 'value' => [['value' => 'anna']]]]]],
            'as Okta asks for it' => ['PATCH', ['Operations' => [['op' => 'remove', 'path' => 'members[value eq "anna"]']]]],
            'by replacing the members' => ['PATCH', ['Operations' => [['op' => 'replace', 'path' => 'members', 'value' => []]]]],
            'by replacing the group' => ['PUT', ['displayName' => 'Marketing', 'members' => []]],
            'by renaming the group' => ['PATCH', ['Operations' => [['op' => 'replace', 'value' => ['displayName' => 'Sales']]]]],
            'by deleting the group' => ['DELETE', null],
        ];
    }

    public function testAMemberIsAddedToAGroup()
    {
        $this->createAnna();
        [, $group] = $this->request('POST', '/Groups', ['displayName' => 'Platform-Owners']);
        $this->assertSame(0, (int) $this->users->getUser('anna')['superuser_access']);

        $this->request('PATCH', '/Groups/' . $group['id'], ['Operations' => [['op' => 'Add', 'path' => 'members', 'value' => [['value' => 'anna']]]]]);

        $this->assertSame(1, (int) $this->users->getUser('anna')['superuser_access']);
        [, $listed] = $this->request('GET', '/Groups', [], ['filter' => 'displayName eq "Platform-Owners"', 'excludedAttributes' => 'members']);
        $this->assertSame(1, $listed['totalResults']);
        $this->assertArrayNotHasKey('members', $listed['Resources'][0]);
    }

    public function testGroupsOfSCIMAndOfTheSignInCountTogether()
    {
        $this->createAnna();
        $this->request('POST', '/Groups', ['displayName' => 'Marketing', 'members' => [['value' => 'anna']]]);

        (new Permissions($this->settings))->sync('anna', ['Platform-Owners']);
        $this->assertSame(1, (int) $this->users->getUser('anna')['superuser_access']);

        (new Permissions($this->settings))->sync('anna', []);
        $this->assertSame(0, (int) $this->users->getUser('anna')['superuser_access']);
        $this->assertSame([1 => 'write'], $this->access('anna'));
    }

    public function testTheServiceDescribesItself()
    {
        $this->assertTrue($this->request('GET', '/ServiceProviderConfig')[1]['patch']['supported']);
        $this->assertSame(2, $this->request('GET', '/ResourceTypes')[1]['totalResults']);
        $this->assertSame(404, $this->request('GET', '/Elsewhere')[0]);
        $this->assertSame(405, $this->request('DELETE', '/Users')[0]);
    }

    private function createAnna(): array
    {
        return $this->request('POST', '/Users', [
            'schemas' => ['urn:ietf:params:scim:schemas:core:2.0:User'],
            'userName' => 'anna',
            'externalId' => 'ext-1',
            'active' => true,
            'emails' => [['value' => 'other@example.com', 'type' => 'home'], ['value' => 'anna@example.com', 'type' => 'work', 'primary' => true]],
        ]);
    }

    private function request(string $method, string $path, ?array $body = null, array $query = []): array
    {
        return Access::doAsSuperUser(fn () => $this->scim->handle($method, $path, $query, $body));
    }

    private function access(string $login): array
    {
        return array_column($this->users->getSitesAccessFromUser($login), 'access', 'site');
    }
}
