/**
 * RebelSAML, a Matomo plugin by Digitalist Open Cloud
 * @license http://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
 */

(function () {
    var ROLES = ['view', 'write', 'admin', 'superuser'];

    function el(tag, className, text) {
        var element = document.createElement(tag);
        element.className = className || '';
        if (text !== undefined) {
            element.textContent = text;
        }
        return element;
    }

    function page(id) {
        var root = document.getElementById(id);
        if (!root) {
            return null;
        }
        var texts = JSON.parse(root.getAttribute('data-texts'));
        var sites = {};
        JSON.parse(root.getAttribute('data-sites')).forEach(function (site) {
            sites[site.id] = site.name;
        });
        var error = root.querySelector('[data-role=error]');

        return {
            root: root,
            sites: sites,
            part: function (role) {
                return root.querySelector('[data-role=' + role + ']');
            },
            text: function (key, values) {
                return (values || []).reduce(function (text, value) {
                    return text.replace('%s', value);
                }, texts[key]);
            },
            api: function (method, parameters) {
                error.hidden = true;
                return window.CoreHome.AjaxHelper.post(
                    { module: 'API', method: 'RebelSAML.' + method },
                    parameters || {},
                    { createErrorNotification: false }
                ).catch(function (message) {
                    error.textContent = String((message && message.message) || message);
                    error.hidden = false;
                    // The error is shown; what waits for the answer is left waiting.
                    return new Promise(function () {});
                });
            },
            siteNames: function (ids) {
                return ids.map(function (id) {
                    return sites[id] || '#' + id;
                }).join(', ');
            }
        };
    }

    function mappingsPage() {
        var view = page('rebelSamlMappings');
        if (!view) {
            return;
        }
        var rows = view.part('rows');
        var preview = view.part('preview');

        function sitesLabel(row) {
            var checked = Array.prototype.filter.call(row.querySelectorAll('input[data-site]'), function (box) {
                return box.checked;
            });
            if (row.querySelector('input[data-all]').checked) {
                return view.text('AllWebsites');
            }
            return checked.length ? checked.map(function (box) {
                return box.getAttribute('data-site') + ': ' + view.sites[box.getAttribute('data-site')];
            }).join(', ') : view.text('ChooseWebsites');
        }

        function refresh(row) {
            var superuser = row.querySelector('select').value === 'superuser';
            var all = row.querySelector('input[data-all]').checked;
            row.querySelector('details').hidden = superuser;
            row.querySelector('[data-everything]').hidden = !superuser;
            Array.prototype.forEach.call(row.querySelectorAll('input[data-site]'), function (box) {
                box.disabled = all;
            });
            row.querySelector('summary').textContent = sitesLabel(row);
            rows.parentNode.hidden = !rows.children.length;
            view.part('empty').hidden = !!rows.children.length;
            preview.hidden = true;
        }

        function checkbox(label, attribute, value, checked) {
            var wrapper = el('label', 'rebelSamlCheck');
            var box = el('input', 'browser-default');
            box.type = 'checkbox';
            box.setAttribute(attribute, value);
            box.checked = checked;
            wrapper.appendChild(box);
            wrapper.appendChild(el('span', '', label));
            return wrapper;
        }

        function addRow(mapping) {
            var row = el('tr');
            var group = el('input', 'browser-default');
            group.type = 'text';
            group.value = mapping.group;
            group.setAttribute('aria-label', view.text('Group'));
            row.appendChild(el('td')).appendChild(group);

            var cell = row.appendChild(el('td'));
            var picker = cell.appendChild(el('details', 'rebelSamlSites'));
            picker.appendChild(el('summary'));
            var list = picker.appendChild(el('div', 'rebelSamlSitesList'));
            list.appendChild(checkbox(view.text('AllWebsites'), 'data-all', '1', mapping.sites === 'all'));
            Object.keys(view.sites).forEach(function (id) {
                var checked = mapping.sites !== 'all' && mapping.sites.indexOf(Number(id)) !== -1;
                list.appendChild(checkbox(id + ': ' + view.sites[id], 'data-site', id, checked));
            });
            var everything = cell.appendChild(el('span', 'rebelSamlMuted', view.text('Everything')));
            everything.setAttribute('data-everything', '1');

            var role = el('select', 'browser-default');
            role.setAttribute('aria-label', view.text('Role'));
            ROLES.forEach(function (name) {
                var option = role.appendChild(el('option', '', view.text('Role_' + name)));
                option.value = name;
            });
            role.value = mapping.role;
            row.appendChild(el('td')).appendChild(role);

            var remove = el('button', 'btn-flat rebelSamlRemove');
            remove.appendChild(el('span', 'icon-delete'));
            remove.type = 'button';
            remove.title = view.text('Remove');
            remove.setAttribute('aria-label', view.text('Remove'));
            remove.addEventListener('click', function () {
                row.remove();
                refresh(row);
            });
            row.appendChild(el('td')).appendChild(remove);

            row.addEventListener('change', function () {
                refresh(row);
            });
            rows.appendChild(row);
            refresh(row);
            return group;
        }

        function read() {
            return JSON.stringify(Array.prototype.map.call(rows.children, function (row) {
                var checked = Array.prototype.filter.call(row.querySelectorAll('input[data-site]'), function (box) {
                    return box.checked;
                }).map(function (box) {
                    return Number(box.getAttribute('data-site'));
                });
                return {
                    group: row.querySelector('input[type=text]').value,
                    sites: row.querySelector('input[data-all]').checked ? 'all' : checked,
                    role: row.querySelector('select').value
                };
            }));
        }

        function describe(change) {
            var parts = [];
            if (change.superuser !== null) {
                parts.push(view.text(change.superuser ? 'BecomesSuperUser' : 'NoLongerSuperUser'));
            }
            change.sites.forEach(function (site) {
                var name = view.siteNames([site.idSite]);
                if (!site.to) {
                    parts.push(view.text('LosesAccess', [name]));
                } else if (!site.from) {
                    parts.push(view.text('GetsAccess', [view.text('Role_' + site.to), name]));
                } else {
                    parts.push(view.text('RoleChanges', [view.text('Role_' + site.from), view.text('Role_' + site.to), name]));
                }
            });
            return parts.join('; ');
        }

        function list(changes, title) {
            if (!changes.length) {
                return;
            }
            preview.appendChild(el('p', 'rebelSamlReviewTitle', view.text(title, [changes.length])));
            var items = preview.appendChild(el('ul'));
            changes.forEach(function (change) {
                var item = items.appendChild(el('li'));
                item.appendChild(el('b', '', change.login));
                item.appendChild(document.createTextNode(' ' + describe(change)));
            });
        }

        function save(applyNow) {
            view.api('saveMappings', { mappings: read(), applyNow: applyNow ? 1 : 0 }).then(function () {
                preview.textContent = '';
                preview.appendChild(el('p', 'rebelSamlReviewTitle', view.text(applyNow ? 'SavedAndApplied' : 'Saved')));
            });
        }

        function button(label, className, applyNow) {
            var element = el('button', className, label);
            element.type = 'button';
            element.addEventListener('click', function () {
                save(applyNow);
            });
            return element;
        }

        view.part('add').addEventListener('click', function () {
            addRow({ group: '', sites: [], role: 'view' }).focus();
        });
        view.part('review').addEventListener('click', function () {
            view.api('previewMappings', { mappings: read() }).then(function (changes) {
                preview.textContent = '';
                list(changes.filter(function (change) {
                    return change.loses;
                }), 'AccountsLose');
                list(changes.filter(function (change) {
                    return !change.loses;
                }), 'AccountsGain');
                if (!changes.length) {
                    preview.appendChild(el('p', 'rebelSamlReviewTitle', view.text('NoAccountChanges')));
                }
                var actions = preview.appendChild(el('p', 'rebelSamlActions'));
                if (changes.length) {
                    actions.appendChild(button(view.text('SaveAndApply'), 'btn', true));
                }
                actions.appendChild(button(view.text(changes.length ? 'SaveForNextSignIn' : 'Save'), changes.length ? 'btn btn-outline' : 'btn', false));
                if (changes.length) {
                    preview.appendChild(el('p', 'rebelSamlMuted', view.text('ApplyHelp')));
                }
                preview.hidden = false;
            });
        });

        view.api('getMappings').then(function (mappings) {
            mappings.forEach(addRow);
            rows.parentNode.hidden = !mappings.length;
            view.part('empty').hidden = !!mappings.length;
        });
    }

    function accountsPage() {
        var view = page('rebelSamlAccounts');
        if (!view) {
            return;
        }
        var rows = view.part('rows');

        function access(account) {
            var cell = el('td');
            var lines = {};
            account.access.forEach(function (entry) {
                var key = entry.role + '|' + entry.origin;
                lines[key] = lines[key] || { role: entry.role, origin: entry.origin, sites: [] };
                lines[key].sites.push(entry.idSite);
            });
            if (account.superuser) {
                cell.appendChild(el('div', '', view.text('Role_superuser')));
            }
            Object.keys(lines).forEach(function (key) {
                var line = cell.appendChild(el('div', '', view.text('Role_' + lines[key].role) + ': ' + view.siteNames(lines[key].sites) + ' '));
                var origin = lines[key].origin;
                line.appendChild(el('span', 'rebelSamlMuted', '(' + (origin === null
                    ? view.text('OriginByHand')
                    : origin === '' ? view.text('OriginDefault') : view.text('OriginGroup', [origin])) + ')'));
            });
            if (!account.superuser && !account.access.length) {
                cell.appendChild(el('span', 'rebelSamlMuted', view.text('NoAccess')));
            }
            return cell;
        }

        function load() {
            view.api('getAccounts', { search: view.part('search').value }).then(function (accounts) {
                rows.textContent = '';
                accounts.forEach(function (account) {
                    var row = rows.appendChild(el('tr'));
                    var name = row.appendChild(el('td', '', account.login));
                    if (account.email !== account.login) {
                        name.appendChild(el('div', 'rebelSamlMuted', account.email));
                    }
                    if (!account.active) {
                        name.appendChild(el('div', 'rebelSamlBadge', view.text('Deactivated')));
                    }
                    row.appendChild(access(account));
                    row.appendChild(el('td', '', account.lastSignIn ? account.lastSignIn + ' UTC' : view.text('NotSignedIn')));
                    var actions = row.appendChild(el('td'));
                    if (!account.active) {
                        var reactivate = actions.appendChild(el('button', 'btn-flat', view.text('Reactivate')));
                        reactivate.type = 'button';
                        reactivate.setAttribute('data-role', 'reactivate');
                        reactivate.addEventListener('click', function () {
                            view.api('reactivateAccount', { login: account.login }).then(load);
                        });
                    }
                    if (account.linked) {
                        var unlink = actions.appendChild(el('button', 'btn-flat', view.text('Unlink')));
                        unlink.type = 'button';
                        unlink.setAttribute('data-role', 'unlink');
                        unlink.addEventListener('click', function () {
                            if (window.confirm(view.text('UnlinkConfirm', [account.login]))) {
                                view.api('unlinkAccount', { login: account.login }).then(load);
                            }
                        });
                    }
                });
                rows.parentNode.hidden = !accounts.length;
                view.part('empty').hidden = !!accounts.length;
            });
        }

        var timer;
        view.part('search').addEventListener('input', function () {
            clearTimeout(timer);
            timer = setTimeout(load, 300);
        });
        load();
    }

    function identityProviderPage() {
        var view = page('rebelSamlIdp');
        if (!view) {
            return;
        }

        function reload() {
            window.location.reload();
        }

        function confirmed() {
            return view.root.getAttribute('data-has-certificate') !== '1' || window.confirm(view.text('ReplaceConfirm'));
        }

        view.root.querySelectorAll('[data-copy]').forEach(function (button) {
            button.addEventListener('click', function () {
                var input = document.getElementById(button.getAttribute('data-copy'));
                input.select();
                navigator.clipboard.writeText(input.value).then(function () {
                    button.textContent = view.text('Copied');
                });
            });
        });
        view.part('saveUrl').addEventListener('click', function () {
            view.api('saveIdpMetadata', { url: view.part('url').value }).then(reload);
        });
        view.part('saveXml').addEventListener('click', function () {
            view.api('saveIdpMetadata', { xml: view.part('xml').value }).then(reload);
        });
        view.part('generate').addEventListener('click', function () {
            if (confirmed()) {
                view.api('generateSpCertificate').then(reload);
            }
        });
        view.part('scimGenerate').addEventListener('click', function () {
            var state = view.part('scimState');
            if (state.getAttribute('data-has-token') === '1' && !window.confirm(view.text('ScimReplaceConfirm'))) {
                return;
            }
            view.api('generateScimToken').then(function (answer) {
                view.part('scimToken').value = answer.token;
                view.part('scimNew').hidden = false;
                state.setAttribute('data-has-token', '1');
            });
        });
        if (view.part('scimRevoke')) {
            view.part('scimRevoke').addEventListener('click', function () {
                if (window.confirm(view.text('ScimRevokeConfirm'))) {
                    view.api('revokeScimToken').then(reload);
                }
            });
        }
        view.part('saveOwn').addEventListener('click', function () {
            if (confirmed()) {
                view.api('setSpCertificate', {
                    certificate: view.part('ownCertificate').value,
                    key: view.part('ownKey').value
                }).then(reload);
            }
        });
    }

    document.addEventListener('DOMContentLoaded', function () {
        mappingsPage();
        accountsPage();
        identityProviderPage();
    });
}());
