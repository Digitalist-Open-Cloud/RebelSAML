// Signs in at a SimpleSAMLphp set up as in tests/simplesamlphp. REBELSAML_SIMPLESAML_URL tells where it is;
// without it the one of the development environment is used, and the tests skip when it is not running.
describe('RebelSAMLSimpleSaml', function () {
    this.fixture = 'Piwik\\Plugins\\RebelSAML\\tests\\Fixtures\\SimpleSamlIdp';

    const params = 'idSite=1&period=day&date=2024-03-05';
    const simpleSaml = process.env.REBELSAML_SIMPLESAML_URL || 'http://simplesamlphp';

    function useMockAuth(on) {
        testEnvironment.testUseMockAuth = on ? 1 : 0;
        testEnvironment.save();
    }

    function signedIn() {
        // The login page can already name the user: anonymous.
        return page.waitForFunction(() => !!window.piwik && !!window.piwik.userLogin && window.piwik.userLogin !== 'anonymous', { timeout: 30000 });
    }

    async function startAtLoginPage() {
        await page.goto('?module=Login');
        await page.waitForSelector('.rebelSamlLogin button');
        await page.click('.rebelSamlLogin button');
    }

    async function signInAtSimpleSaml() {
        await page.waitForSelector('#username');
        await page.type('#username', 'anna');
        await page.type('#password', 'rebelsaml-test');
        await page.click('#submit_button');
        await signedIn();
    }

    before(async function () {
        testEnvironment.pluginsToLoad = ['RebelSAML'];
        useMockAuth(true);
        await page.goto(`?module=RebelSAML&action=status&${params}`);
        await page.waitForSelector('#rebelSamlStatus li');
        const first = await page.evaluate(() => document.querySelector('#rebelSamlStatus li').innerText.replace(/\s+/g, ' ').trim());
        if (first !== `The identity provider is set up. ${simpleSaml}/simplesaml/idp`) {
            if (process.env.REBELSAML_SIMPLESAML_URL) {
                throw new Error(`SimpleSAMLphp was not reached at ${simpleSaml}.`);
            }
            this.skip();
        }
        useMockAuth(false);
    });

    after(function () {
        useMockAuth(true);
    });

    it('should sign in and give the access of the groups', async function () {
        await startAtLoginPage();
        await signInAtSimpleSaml();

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

    it('should end the session at the identity provider when logging out of Matomo', async function () {
        // A request of the dashboard that is answered after the logout starts a session of its own.
        await page.waitForNetworkIdle();
        await page.goto('?module=Login&action=logout');
        await page.waitForSelector('.rebelSamlLogin button');
        await page.click('.rebelSamlLogin button');
        await page.waitForSelector('#username');

        expect(await page.evaluate(() => window.location.origin)).to.equal(simpleSaml);
    });

    it('should know the person again at the next sign-in', async function () {
        await signInAtSimpleSaml();

        expect(await page.evaluate(() => window.piwik.userLogin)).to.equal('anna@example.org');
    });

    it('should end the session in Matomo when logging out at the identity provider', async function () {
        await page.waitForNetworkIdle();
        const done = `${simpleSaml}/simplesaml/module.php/core/welcome`;
        await page.goto(`${simpleSaml}/simplesaml/module.php/saml/idp/singleLogout?ReturnTo=${encodeURIComponent(done)}`);
        // SimpleSAMLphp only comes back here after it took the answer of Matomo.
        await page.waitForFunction((address) => window.location.href.startsWith(address), { timeout: 30000 }, done);

        await page.goto(`?module=CoreHome&action=index&${params}`);
        await page.waitForSelector('.rebelSamlLogin button');

        expect(await page.$('#login_form_login')).to.not.equal(null);
    });
});
