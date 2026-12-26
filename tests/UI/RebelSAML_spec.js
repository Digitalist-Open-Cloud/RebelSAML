describe('RebelSAML', function () {
    this.fixture = 'Piwik\\Plugins\\RebelSAML\\tests\\Fixtures\\LinkedAccounts';

    const params = 'idSite=1&period=day&date=2024-03-05';

    before(function () {
        testEnvironment.pluginsToLoad = ['RebelSAML'];
        testEnvironment.save();
    });

    function texts(selector) {
        return page.evaluate((one) => [...document.querySelectorAll(one)]
            .map((element) => element.innerText.replace(/\s+/g, ' ').trim()), selector);
    }

    function set(selector, value) {
        return page.evaluate((one, to) => {
            const input = document.querySelector(one);
            if (input.type === 'checkbox') {
                input.checked = to;
            } else {
                input.value = to;
            }
            input.dispatchEvent(new Event('change', { bubbles: true }));
        }, selector, value);
    }

    it('should tell how single sign-on is set up', async function () {
        await page.goto(`?module=RebelSAML&action=status&${params}`);
        await page.waitForSelector('#rebelSamlStatus li');

        const checks = await texts('#rebelSamlStatus li');
        expect(checks[0]).to.equal('The identity provider is set up. https://idp.example/entity');
        expect(checks).to.include.members(['Matomo does not sign its requests.', 'Linked accounts: 2', 'Group mappings: 1']);
        expect(await texts('#rebelSamlWarnings li')).to.include(
            'A certificate of the identity provider runs out within 30 days, or has run out. Sign-ins stop when no certificate is valid.'
        );
        expect(await texts('#rebelSamlRefusals tbody td:nth-child(n+2)')).to.deep.equal(['not known', 'Invalid audience for this Response']);
    });

    it('should tell that a result of a test is shown once', async function () {
        await page.goto(`?module=RebelSAML&action=testResult&token=abc&${params}`);
        await page.waitForSelector('#rebelSamlTestResult p');

        expect(await texts('#rebelSamlTestResult .rebelSamlEmpty')).to.deep.equal(['There is no result to show. A result is shown once.']);
    });

    it('should give the values the identity provider needs', async function () {
        await page.goto(`?module=RebelSAML&action=identityProvider&${params}`);
        await page.waitForSelector('#rebelSamlSpAcsUrl');

        const acs = await page.evaluate(() => document.querySelector('#rebelSamlSpAcsUrl').value);
        expect(acs).to.match(/module=RebelSAML&action=acs$/);
        expect(await texts('#rebelSamlIdp [data-role=current]')).to.deep.equal([
            'In use now: https://idp.example/entity, sign-in at https://idp.example/sso.',
        ]);
    });

    it('should refuse metadata that describes no identity provider', async function () {
        await set('#rebelSamlIdp [data-role=xml]', '<nothing/>');
        await page.click('#rebelSamlIdp [data-role=saveXml]');
        await page.waitForSelector('#rebelSamlIdp [data-role=error]:not([hidden])');

        expect(await texts('#rebelSamlIdp [data-role=error]')).to.deep.equal([
            'The metadata could not be read, or it lacks an entity ID, a sign-in address or a signing certificate.',
        ]);
    });

    it('should make a certificate for Matomo', async function () {
        expect(await texts('#rebelSamlIdp [data-role=certificate]')).to.deep.equal(['Matomo has no certificate.']);

        await Promise.all([page.waitForNavigation(), page.click('#rebelSamlIdp [data-role=generate]')]);
        await page.waitForSelector('#rebelSamlIdp [data-role=certificate] a');

        expect((await texts('#rebelSamlIdp [data-role=certificate]'))[0]).to.match(/^The certificate is valid until .+ Download the certificate$/);
    });

    it('should make a token for SCIM and show it once', async function () {
        expect(await texts('#rebelSamlIdp [data-role=scimState]')).to.deep.equal(['SCIM is off: there is no token.']);

        await page.click('#rebelSamlIdp [data-role=scimGenerate]');
        await page.waitForSelector('#rebelSamlIdp [data-role=scimNew]:not([hidden])');
        const token = await page.evaluate(() => document.querySelector('#rebelSamlScimToken').value);
        expect(token).to.match(/^[a-f0-9]{64}$/);

        await page.reload();
        await page.waitForSelector('#rebelSamlIdp [data-role=scimRevoke]');
        expect(await texts('#rebelSamlIdp [data-role=scimState]')).to.deep.equal(['SCIM is on: a token is in use.']);
        expect(await page.evaluate(() => document.querySelector('#rebelSamlScimToken').value)).to.equal('');
    });

    it('should show the saved mappings', async function () {
        await page.goto(`?module=RebelSAML&action=groupMappings&${params}`);
        await page.waitForSelector('#rebelSamlMappings tbody tr');

        expect(await texts('#rebelSamlMappings summary')).to.deep.equal(['1: Corporate Website, 3: Company Blog']);
        expect(await texts('#secondNavBar li.active ul a')).to.include.members(['Group mappings', 'Accounts']);
    });

    it('should tell who is changed before anything is saved', async function () {
        await set('#rebelSamlMappings tbody tr:nth-child(1) input[data-site="3"]', false);
        await page.click('#rebelSamlMappings [data-role=add]');
        await set('#rebelSamlMappings tbody tr:nth-child(2) input[type=text]', 'Web Analytics');
        await set('#rebelSamlMappings tbody tr:nth-child(2) select', 'superuser');
        await page.click('#rebelSamlMappings [data-role=review]');
        await page.waitForSelector('#rebelSamlMappings [data-role=preview] li');

        expect(await texts('#rebelSamlMappings [data-role=preview] .rebelSamlReviewTitle')).to.deep.equal([
            'Accounts that lose access: 2',
        ]);
        expect(await texts('#rebelSamlMappings [data-role=preview] li')).to.deep.equal([
            'anna no access any more: Company Blog',
            'jonas becomes super user; no access any more: Company Blog',
        ]);
    });

    it('should hide the websites of a mapping that gives everything', async function () {
        expect(await texts('#rebelSamlMappings tbody tr:nth-child(2) [data-everything]')).to.deep.equal(['Everything in Matomo']);
    });

    it('should save the mappings and apply them', async function () {
        await page.click('#rebelSamlMappings [data-role=review]');
        await page.waitForSelector('#rebelSamlMappings [data-role=preview] button');
        await page.click('#rebelSamlMappings [data-role=preview] button');
        await page.waitForFunction(() => !document.querySelector('#rebelSamlMappings [data-role=preview] button'));

        expect(await texts('#rebelSamlMappings [data-role=preview]')).to.deep.equal([
            'The mappings are saved and applied to all linked accounts.',
        ]);
    });

    it('should refuse a mapping without a website', async function () {
        await page.click('#rebelSamlMappings [data-role=add]');
        await set('#rebelSamlMappings tbody tr:nth-child(3) input[type=text]', 'Sales');
        await page.click('#rebelSamlMappings [data-role=review]');
        await page.waitForSelector('#rebelSamlMappings [data-role=error]:not([hidden])');

        expect(await texts('#rebelSamlMappings [data-role=error]')).to.deep.equal([
            'The mapping of the group Sales needs a role and at least one website.',
        ]);
    });

    it('should list the accounts with where their access comes from', async function () {
        await page.goto(`?module=RebelSAML&action=accounts&${params}`);
        await page.waitForSelector('#rebelSamlAccounts tbody tr');

        expect(await texts('#rebelSamlAccounts tbody td:nth-child(2)')).to.deep.equal([
            'View: Corporate Website (group Marketing)',
            'Super user View: Corporate Website (group Marketing)',
        ]);
    });

    it('should find an account', async function () {
        await page.type('#rebelSamlAccounts [data-role=search]', 'jonas');
        await page.waitForFunction(() => document.querySelectorAll('#rebelSamlAccounts tbody tr').length === 1);

        expect(await texts('#rebelSamlAccounts tbody td:nth-child(1)')).to.deep.equal(['jonas jonas@example.com']);
    });

    it('should unlink an account after confirming', async function () {
        page.once('dialog', (dialog) => dialog.accept());
        await page.click('#rebelSamlAccounts tbody button');
        await page.waitForSelector('#rebelSamlAccounts [data-role=empty]:not([hidden])');

        expect(await texts('#rebelSamlAccounts [data-role=empty]')).to.deep.equal(['No account is linked.']);
    });
});
