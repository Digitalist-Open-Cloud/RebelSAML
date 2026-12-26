// Signs in at a Keycloak with the realm of tests/keycloak. REBELSAML_KEYCLOAK_URL tells where it is;
// without it the Keycloak of the development environment is used, and the tests skip when it is not running.
const fs = require('fs');
const path = require('path');

describe('RebelSAMLKeycloak', function () {
    this.fixture = 'Piwik\\Plugins\\RebelSAML\\tests\\Fixtures\\KeycloakIdp';

    const params = 'idSite=1&period=day&date=2024-03-05';
    const keycloak = process.env.REBELSAML_KEYCLOAK_URL || 'http://keycloak:8080';
    let matomoHost;

    function texts(selector) {
        return page.evaluate((one) => [...document.querySelectorAll(one)]
            .map((element) => element.innerText.replace(/\s+/g, ' ').trim()), selector);
    }

    function useMockAuth(on) {
        testEnvironment.testUseMockAuth = on ? 1 : 0;
        testEnvironment.save();
    }

    // Fills in the login form of Keycloak, and waits until the browser is back in Matomo.
    async function signInAtKeycloak() {
        await page.waitForSelector('#username');
        await page.type('#username', 'anna');
        await page.type('#password', 'rebelsaml-test');
        await page.click('#kc-login');
        await page.waitForFunction((host) => window.location.host === host && document.readyState === 'complete', { timeout: 30000 }, matomoHost);
    }

    before(async function () {
        testEnvironment.pluginsToLoad = ['RebelSAML'];
        useMockAuth(true);
        await page.goto(`?module=RebelSAML&action=status&${params}`);
        await page.waitForSelector('#rebelSamlStatus li');
        matomoHost = await page.evaluate(() => window.location.host);
        const isSetUp = (await texts('#rebelSamlStatus li'))[0].startsWith('The identity provider is set up.');
        if (!isSetUp && process.env.REBELSAML_KEYCLOAK_URL) {
            throw new Error(`Keycloak was not reached at ${keycloak}.`);
        }
        if (!isSetUp) {
            this.skip();
        }
    });

    after(function () {
        useMockAuth(true);
    });

    it('should have read the identity provider from its metadata address', async function () {
        const checks = await texts('#rebelSamlStatus li');

        expect(checks[0]).to.equal(`The identity provider is set up. ${keycloak}/realms/rebelsaml`);
        expect(checks[1]).to.contain('read again every day');
    });

    it('should be refused by the identity provider when the signature is of another key', async function () {
        await page.goto(`?module=RebelSAML&action=identityProvider&${params}`);
        await page.waitForSelector('#rebelSamlIdp [data-role=generate]');
        await page.evaluate(() => { window.confirm = () => true; });
        await Promise.all([page.waitForNavigation(), page.click('#rebelSamlIdp [data-role=generate]')]);

        await page.goto(`?module=RebelSAML&action=status&${params}`);
        await page.waitForSelector('form[action*="testLogin"] button');
        await page.click('form[action*="testLogin"] button');
        await page.waitForSelector('#kc-error-message');

        expect(await page.$('#username')).to.equal(null);
    });

    it('should take the certificate the identity provider knows', async function () {
        const pair = (extension) => fs.readFileSync(path.join(__dirname, `../keycloak/matomo.${extension}`), 'utf8');
        await page.goto(`?module=RebelSAML&action=identityProvider&${params}`);
        await page.waitForSelector('#rebelSamlIdp [data-role=saveOwn]');
        await page.evaluate((certificate, key) => {
            window.confirm = () => true;
            document.querySelector('#rebelSamlOwnCertificate').value = certificate;
            document.querySelector('#rebelSamlOwnKey').value = key;
            document.querySelector('#rebelSamlOwnKey').closest('details').open = true;
        }, pair('crt'), pair('key'));
        await Promise.all([page.waitForNavigation(), page.click('#rebelSamlIdp [data-role=saveOwn]')]);
        await page.waitForSelector('#rebelSamlIdp [data-role=certificate] a');

        expect((await texts('#rebelSamlIdp [data-role=certificate]'))[0]).to.match(/^The certificate is valid until /);
        await page.goto(`?module=RebelSAML&action=status&${params}`);
        await page.waitForSelector('form[action*="testLogin"] button');
    });

    it('should show what the identity provider sends without signing anyone in', async function () {
        await page.click('form[action*="testLogin"] button');
        await signInAtKeycloak();
        await page.waitForSelector('#rebelSamlTestResult table');

        expect(await texts('#rebelSamlTestResult .rebelSamlOk')).to.deep.equal([
            'This sign-in would be accepted. A new account anna@example.org is made.',
        ]);
        const rows = await texts('#rebelSamlTestResult tbody tr');
        expect(rows[0]).to.equal('NameID anna');
        expect(rows[1]).to.equal('Email address anna@example.org');
        expect(rows[3]).to.equal('Groups Marketing, Sales');
        expect(rows[4]).to.equal('Access from the groups View: Corporate Website (group Marketing) View: Company Blog (group Marketing)');
    });

    it('should not have made an account by testing', async function () {
        await page.goto(`?module=RebelSAML&action=accounts&${params}`);
        await page.waitForSelector('#rebelSamlAccounts [data-role=empty]:not([hidden])');

        expect(await texts('#rebelSamlAccounts [data-role=empty]')).to.deep.equal(['No account is linked.']);
    });

    it('should end the session at the identity provider when logging out of Matomo', async function () {
        useMockAuth(false);
        await page.goto('?module=Login');
        await page.waitForSelector('.rebelSamlLogin button');
        // The test left a session at Keycloak, so this sign-in needs no password.
        await page.click('.rebelSamlLogin button');
        // The login page can already name the user: anonymous.
        await page.waitForFunction(() => !!window.piwik && !!window.piwik.userLogin && window.piwik.userLogin !== 'anonymous', { timeout: 30000 });
        expect(await page.evaluate(() => window.piwik.userLogin)).to.equal('anna@example.org');

        // A request of the dashboard that is answered after the logout starts a session of its own.
        await page.waitForNetworkIdle();
        await page.goto('?module=Login&action=logout');
        await page.waitForSelector('.rebelSamlLogin button');
        await page.click('.rebelSamlLogin button');
        await page.waitForSelector('#username');

        expect(await page.evaluate(() => window.location.origin)).to.equal(keycloak);
    });

    it('should sign in and give the access of the groups', async function () {
        await signInAtKeycloak();
        await page.waitForFunction(() => !!window.piwik && !!window.piwik.userLogin && window.piwik.userLogin !== 'anonymous');

        expect(await page.evaluate(() => window.piwik.userLogin)).to.equal('anna@example.org');
        const sites = await page.evaluate(async () => {
            const answer = await fetch('index.php?module=API&method=SitesManager.getSitesIdWithAtLeastViewAccess&format=json', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: `token_auth=${window.piwik.token_auth}&force_api_session=1`,
            });
            return answer.json();
        });
        expect(sites.map(Number)).to.deep.equal([1, 3]);
    });

    it('should end the session in Matomo when logging out at the identity provider', async function () {
        await page.waitForNetworkIdle();
        await page.goto(`${keycloak}/realms/rebelsaml/protocol/openid-connect/logout`);
        await page.waitForSelector('#kc-logout');
        await Promise.all([page.waitForNavigation(), page.click('#kc-logout')]);
        await page.waitForFunction((origin) => window.location.origin === origin && document.readyState === 'complete', { timeout: 30000 }, keycloak);
        // Keycloak shows an error when it does not take the answer of Matomo.
        expect(await page.$('#kc-error-message')).to.equal(null);

        await page.goto(`?module=CoreHome&action=index&${params}`);
        await page.waitForSelector('.rebelSamlLogin button');

        expect(await page.$('#login_form_login')).to.not.equal(null);
    });

    it('should list the account with its groups', async function () {
        useMockAuth(true);
        await page.goto(`?module=RebelSAML&action=accounts&${params}`);
        await page.waitForSelector('#rebelSamlAccounts tbody tr');

        expect(await texts('#rebelSamlAccounts tbody td:nth-child(2)')).to.deep.equal([
            'View: Corporate Website, Company Blog (group Marketing)',
        ]);
    });
});
