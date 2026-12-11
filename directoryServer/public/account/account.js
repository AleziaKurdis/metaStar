(() => {
    'use strict';

    const TOKEN_KEY = 'overteAccountToken';
    const token = sessionStorage.getItem(TOKEN_KEY) || '';
    const accountId = sessionStorage.getItem('overteAccountId') || '';
    const status = document.getElementById('status');
    let latestGeneratedToken = '';

    function setStatus(message, type) {
        status.textContent = message;
        status.className = 'status' + (type ? ' ' + type : '');
    }

    function showInline(elementId, message, type) {
        const element = document.getElementById(elementId);
        element.textContent = message;
        element.className = 'inline-message' + (type ? ' ' + type : '');
        element.hidden = false;
    }

    function fail(message) {
        setStatus(message + ' Redirecting to sign in…', 'error');
        window.setTimeout(() => window.location.replace('../login/'), 1800);
    }

    async function request(path, options = {}) {
        const headers = Object.assign({
            'Accept': 'application/json',
            'Authorization': 'Bearer ' + token
        }, options.headers || {});
        const response = await fetch(path, Object.assign({}, options, { headers }));
        let result;
        try { result = await response.json(); } catch (_) { throw new Error('The server returned an invalid response.'); }
        if (!response.ok || result.status !== 'success') {
            throw new Error(result.error || 'The request could not be completed.');
        }
        return result.data || {};
    }

    function formatDate(value) {
        if (!value) return 'Not yet reported';
        const date = new Date(value);
        return Number.isNaN(date.getTime()) ? 'Not yet reported' : date.toLocaleString();
    }

    function makeText(tag, className, value) {
        const element = document.createElement(tag);
        if (className) element.className = className;
        element.textContent = value;
        return element;
    }

    function openDomainDetails(domain) {
        const dialog = document.getElementById('domain-details-dialog');
        const title = document.getElementById('domain-details-title');
        const content = document.getElementById('domain-details-fields');
        title.textContent = domain.name || 'Domain details';
        content.textContent = '';
        const rows = [
            ['Domain Name', domain.name || '—'],
            ['Users', String(domain.num_users ?? 0)],
            ['ICE Server', domain.ice_server_address || '—'],
            ['Domain ID', domain.domainId || domain.id || '—'],
            ['Owner Account ID', domain.sponsor_account_id || '—'],
            ['Protocol', domain.protocol_version || '—'],
            ['Version', domain.version || '—']
        ];
        rows.forEach(([label, value]) => {
            const wrapper = document.createElement('div');
            wrapper.className = 'domain-detail-row';
            wrapper.append(makeText('dt', '', label), makeText('dd', '', value));
            content.appendChild(wrapper);
        });
        const keyDetails = document.createElement('details');
        keyDetails.className = 'domain-public-key';
        keyDetails.appendChild(makeText('summary', '', 'Public Key'));
        const key = document.createElement('pre');
        key.textContent = domain.public_key || 'No public key registered';
        keyDetails.appendChild(key);
        content.appendChild(keyDetails);
        dialog.showModal();
    }

    let accountDomains = [];
    let selectedPlace = null;

    async function loadDomains() {
        const data = await request('../api/v1/user/domains');
        accountDomains = Array.isArray(data.domains) ? data.domains : [];
        const container = document.getElementById('domains');
        container.textContent = '';
        const domains = accountDomains;
        if (!domains.length) {
            container.appendChild(makeText('p', 'muted', 'No domains have registered with this directory for your account yet.'));
            return;
        }
        domains.forEach((domain) => {
            const card = document.createElement('article');
            card.className = 'domain-card';
            const heading = document.createElement('div');
            heading.className = 'domain-heading';
            const openDetails = makeText('button', 'domain-open-button', domain.name || 'Unnamed domain');
            openDetails.type = 'button';
            openDetails.addEventListener('click', () => openDomainDetails(domain));
            heading.appendChild(openDetails);
            const hasHeartbeat = !!domain.time_of_last_heartbeat;
            const isOnline = domain.active === true;
            const stateClass = isOnline ? 'state online' : (hasHeartbeat ? 'state offline' : 'state awaiting');
            const stateLabel = isOnline ? 'Online' : (hasHeartbeat ? 'Offline' : 'Awaiting first heartbeat');
            heading.appendChild(makeText('span', stateClass, stateLabel));
            card.appendChild(heading);
            const remove = makeText('button', 'danger-button', 'Delete');
            remove.type = 'button';
            remove.addEventListener('click', () => deleteDomain(domain));
            const details = document.createElement('dl');
            details.className = 'domain-details';
            const rows = [
                ['Version', domain.version || '—'],
                ['Users', String(domain.num_users ?? 0)],
                ['Network address', [domain.network_address || '', domain.network_port || ''].filter(Boolean).join(':') || 'Not configured'],
                ['Last heartbeat', formatDate(domain.time_of_last_heartbeat)]
            ];
            rows.forEach(([label, value]) => {
                const wrapper = document.createElement('div');
                wrapper.append(makeText('dt', '', label), makeText('dd', '', value));
                details.appendChild(wrapper);
            });
            card.appendChild(details);
            card.appendChild(remove);
            container.appendChild(card);
        });
    }

    async function deleteDomain(domain) {
        const name = domain.name || 'Unnamed domain';
        if (!window.confirm('Delete domain "' + name + '"? This removes its directory registration. Its registered places may remain in the directory without an associated domain.')) return;
        try {
            await request('../api/v1/domains/' + encodeURIComponent(domain.domainId || domain.id), { method: 'DELETE' });
            await loadDomains();
            setStatus('Domain deleted.');
        } catch (error) {
            setStatus(error.message, 'error');
        }
    }

    async function loadTokens() {
        const data = await request('../api/v1/tokens?per_page=100');
        const container = document.getElementById('domain-tokens');
        container.textContent = '';
        const tokens = (Array.isArray(data.tokens) ? data.tokens : []).filter((item) =>
            Array.isArray(item.scope) && item.scope.includes('domain')
        );
        if (!tokens.length) {
            container.appendChild(makeText('p', 'muted', 'No domain access tokens have been generated for this account.'));
            return;
        }
        tokens.forEach((item) => {
            const card = document.createElement('article');
            card.className = 'token-card';
            const info = document.createElement('div');
            info.appendChild(makeText('strong', '', 'Domain access token'));
            info.appendChild(makeText('span', 'token-meta', 'Created ' + formatDate(item.creation_time) + ' · Expires ' + formatDate(item.expiration_time)));
            const revoke = document.createElement('button');
            revoke.type = 'button';
            revoke.className = 'danger-button';
            revoke.textContent = 'Revoke';
            revoke.addEventListener('click', async () => {
                if (!window.confirm('Revoke this domain access token? Any domain server using it will lose access.')) return;
                revoke.disabled = true;
                try {
                    await request('../api/v1/account/' + encodeURIComponent(accountId) + '/tokens/' + encodeURIComponent(item.tokenId || item.id), { method: 'DELETE' });
                    await loadTokens();
                    showInline('token-management-message', 'Domain access token revoked.', 'success');
                } catch (error) {
                    revoke.disabled = false;
                    showInline('token-management-message', error.message, 'error');
                }
            });
            card.append(info, revoke);
            container.appendChild(card);
        });
    }

    function placeThumbnail(value, className = 'place-thumbnail') {
        const image = document.createElement('img');
        image.className = className;
        image.alt = '';
        image.loading = 'lazy';
        if (value && /^(https?:|\/|data:image\/)/i.test(String(value))) {
            image.src = String(value);
            image.addEventListener('error', () => { image.replaceWith(placePlaceholder(className)); });
        } else {
            return placePlaceholder(className);
        }
        return image;
    }

    function placePlaceholder(className) {
        const placeholder = document.createElement('div');
        placeholder.className = className + ' place-thumbnail-placeholder';
        placeholder.setAttribute('aria-label', 'No thumbnail');
        return placeholder;
    }

    function openPlaceDetails(place) {
        const content = document.getElementById('place-details-fields');
        content.replaceChildren();
        const header = document.createElement('div');
        header.className = 'place-detail-header';
        header.appendChild(placeThumbnail(place.thumbnail, 'place-detail-thumbnail'));
        const title = document.createElement('div');
        title.className = 'place-detail-title';
        title.append(makeText('h3', '', place.name || 'Unnamed place'));
        title.append(makeText('strong', '', Number(place.current_attendance || 0).toLocaleString() + ' users'));
        header.appendChild(title);
        content.appendChild(header);
        [
            ['Description', place.description || '—'],
            ['Visible in Place List', (place.visibleInPlacelist ?? true) ? 'Yes' : 'No'],
            ['Images', Array.isArray(place.images) ? place.images.join('\n') : ''],
            ['Tags', Array.isArray(place.tags) ? place.tags.join('\n') : ''],
            ['Maturity', place.maturity || 'unrated'],
            ['Address', place.address || place.path || '—']
        ].forEach(([label, value]) => {
            const wrapper = document.createElement('div');
            wrapper.className = 'place-detail-row';
            wrapper.append(makeText('dt', '', label), makeText('dd', '', value));
            content.appendChild(wrapper);
        });
        const domainDetails = document.createElement('details');
        domainDetails.className = 'place-domain-details';
        domainDetails.appendChild(makeText('summary', '', 'Domain'));
        const domain = place.domain || {};
        [
            ['Domain ID', domain.domainId || domain.id || '—'],
            ['Domain Name', domain.name || '—'],
            ['Domain Network Address', [domain.network_address || '', domain.network_port || ''].filter(Boolean).join(':') || '—'],
            ['Domain ICE Server', domain.ice_server_address || '—'],
            ['Domain Last Checked In', domain.time_of_last_heartbeat || '—']
        ].forEach(([label, value]) => {
            const wrapper = document.createElement('div');
            wrapper.className = 'place-domain-row';
            wrapper.append(makeText('dt', '', label), makeText('dd', '', value));
            domainDetails.appendChild(wrapper);
        });
        content.appendChild(domainDetails);
        selectedPlace = place;
        document.getElementById('place-details-title').textContent = place.name || 'Place details';
        document.getElementById('place-details-dialog').showModal();
    }

    async function deletePlace(place) {
        if (!window.confirm('Permanently delete place "' + (place.name || 'Unnamed place') + '" and its place access token?')) return;
        try {
            await request('../api/v1/user/places/' + encodeURIComponent(place.id || place.placeId), { method: 'DELETE' });
            await loadPlaces();
            setStatus('Place deleted.');
        } catch (error) {
            setStatus(error.message, 'error');
        }
    }

    function openAddPlaceEditor() {
        const dialog = document.getElementById('place-editor-dialog');
        const form = document.getElementById('place-editor-form');
        const select = document.getElementById('place-domain');
        const message = document.getElementById('place-editor-message');
        form.reset();
        document.getElementById('place-editor-dialog').dataset.mode = 'create';
        ['place-thumbnail', 'place-images', 'place-tags', 'place-maturity', 'place-domain'].forEach((id) => {
            document.getElementById(id).closest('.place-editor-field').hidden =
                ['place-thumbnail', 'place-images', 'place-tags', 'place-maturity'].includes(id) ? true : false;
        });
        document.getElementById('place-domain').disabled = false;
        document.querySelector('#place-editor-dialog h2').textContent = 'Add Place';
        document.getElementById('place-editor-submit').textContent = 'Create';
        document.getElementById('place-name').disabled = false;
        message.textContent = '';
        message.hidden = true;
        select.replaceChildren();
        const placeholder = document.createElement('option');
        placeholder.value = '';
        placeholder.textContent = 'Select a domain';
        placeholder.disabled = true;
        placeholder.selected = true;
        select.appendChild(placeholder);
        accountDomains.forEach((domain) => {
            const option = document.createElement('option');
            option.value = domain.id || domain.domainId || '';
            option.textContent = (domain.name || 'Unnamed domain') +
                (domain.network_address ? ' · ' + domain.network_address + (domain.network_port ? ':' + domain.network_port : '') : '');
            if (!domain.network_address) {
                option.disabled = true;
                option.textContent += ' (no network address)';
            }
            select.appendChild(option);
        });
        const submit = document.getElementById('place-editor-submit');
        submit.disabled = !accountDomains.some(domain => !!domain.network_address);
        if (!accountDomains.length) {
            message.textContent = 'Register a domain before creating a place.';
            message.hidden = false;
        } else if (!accountDomains.some(domain => !!domain.network_address)) {
            message.textContent = 'None of your domains has a network address yet.';
            message.hidden = false;
        }
        dialog.showModal();
    }

    async function submitAddPlace(event) {
        event.preventDefault();
        const form = event.currentTarget;
        if (!form.reportValidity()) return;
        const button = document.getElementById('place-editor-submit');
        const message = document.getElementById('place-editor-message');
        const name = document.getElementById('place-name').value.trim();
        const descriptionField = document.getElementById('place-description');
        const description = descriptionField.value.trim();
        const address = document.getElementById('place-address').value.trim();
        const domainId = document.getElementById('place-domain').value;
        const thumbnail = document.getElementById('place-thumbnail').value.trim();
        const images = document.getElementById('place-images').value.split(/\r?\n/).map(value => value.trim()).filter(Boolean);
        const tags = document.getElementById('place-tags').value.split(/\r?\n/).map(value => value.trim()).filter(Boolean);
        const maturity = document.getElementById('place-maturity').value;
        const visibleInPlacelist = document.getElementById('place-visible-in-placelist').checked;
        if (thumbnail && !/^https?:\/\//i.test(thumbnail)) { showInline('place-editor-message', 'Thumbnail must be an HTTP(S) URL.', 'error'); return; }
        if (images.some(value => !/^https?:\/\//i.test(value))) { showInline('place-editor-message', 'Every image must be an HTTP(S) URL.', 'error'); return; }
        if (!description) {
            descriptionField.setCustomValidity('Description is required.');
            descriptionField.reportValidity();
            descriptionField.setCustomValidity('');
            return;
        }
        button.disabled = true;
        button.textContent = 'Creating…';
        message.hidden = true;
        try {
            const dialog = document.getElementById('place-editor-dialog');
            if (dialog.dataset.mode === 'edit' && selectedPlace) {
                const id = encodeURIComponent(selectedPlace.id || selectedPlace.placeId);
                const changes = { name, description, thumbnail, images, tags, maturity, path: address, visibleInPlacelist };
                for (const [field, value] of Object.entries(changes)) {
                    await request('../api/v1/places/' + id + '/field/' + field, {
                        method: 'POST', body: JSON.stringify({ set: value })
                    });
                }
                dialog.close();
                await loadPlaces();
                setStatus('Place updated successfully.');
            } else {
                await request('../api/v1/user/places', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({ place: { name, description, address, domainId, thumbnail, images, tags, maturity, visibleInPlacelist } })
                });
                dialog.close();
                await loadPlaces();
                setStatus('Place created successfully.');
            }
        } catch (error) {
            message.textContent = error.message;
            message.hidden = false;
            message.className = 'inline-message error';
        } finally {
            button.disabled = false;
            button.textContent = 'Create';
        }
    }

    async function loadPlaces() {
        const data = await request('../api/v1/user/places');
        const container = document.getElementById('places');
        const footer = document.getElementById('places-footer');
        container.replaceChildren();
        const places = Array.isArray(data.places) ? data.places : [];
        if (!places.length) {
            const row = document.createElement('tr');
            const cell = makeText('td', 'account-table-empty', 'You do not have any places associated with your account yet.');
            cell.colSpan = 6;
            row.appendChild(cell);
            container.appendChild(row);
            footer.textContent = '0 places';
            return;
        }
        places.forEach((place) => {
            const row = document.createElement('tr');
            const thumbnail = document.createElement('td');
            thumbnail.appendChild(placeThumbnail(place.thumbnail));
            row.appendChild(thumbnail);

            const nameCell = document.createElement('td');
            const name = makeText('button', 'place-name-button', place.name || 'Unnamed place');
            name.type = 'button';
            name.addEventListener('click', () => openPlaceDetails(place));
            nameCell.appendChild(name);
            row.appendChild(nameCell);

            row.appendChild(makeText('td', '', place.maturity || 'unrated'));
            row.appendChild(makeText('td', '', (place.visibleInPlacelist ?? true) ? 'Yes' : 'No'));
            row.appendChild(makeText('td', '', place.domain?.name || '—'));

            const actions = makeText('td', 'account-actions-cell', '');
            const remove = makeText('button', 'danger-button', 'Delete');
            remove.type = 'button';
            remove.addEventListener('click', () => deletePlace(place));
            actions.appendChild(remove);
            row.appendChild(actions);
            container.appendChild(row);
        });
        footer.textContent = places.length.toLocaleString() + (places.length === 1 ? ' place' : ' places');
    }

    let currentAccount = null;

    function setAccountImage(containerId, url, className, emptyLabel) {
        const container = document.getElementById(containerId);
        container.replaceChildren();
        if (url && /^(https?:|\/|data:image\/)/i.test(String(url))) {
            const image = document.createElement('img');
            image.className = className;
            image.alt = '';
            image.loading = 'lazy';
            image.src = String(url);
            image.addEventListener('error', () => {
                container.replaceChildren(makeText('span', 'account-image-empty', emptyLabel));
            });
            container.appendChild(image);
        } else {
            container.appendChild(makeText('span', 'account-image-empty', emptyLabel));
        }
    }

    function renderAccount(account) {
        currentAccount = account;
        document.getElementById('account-id').textContent = account.accountId || '—';
        document.getElementById('account-username').textContent = account.username || '—';
        document.getElementById('account-email').textContent = account.email || '—';
        document.getElementById('account-online').textContent = account.location?.online ? 'Online' : 'Offline';
        document.getElementById('account-created').textContent = formatDate(account.when_account_created);
        const images = account.images || {};
        setAccountImage('account-hero', images.hero, 'account-hero-image', 'No hero image');
        setAccountImage('account-tiny', images.tiny, 'account-tiny-image', 'No tiny image');
        setAccountImage('account-thumbnail', images.thumbnail, 'account-thumbnail-image', 'No thumbnail');
    }

    async function loadAccount() {
        const data = await request('../api/v1/account/' + encodeURIComponent(accountId));
        renderAccount(data.account || {});
    }

    function openAccountEditor() {
        if (!currentAccount) return;
        document.getElementById('account-edit-username').value = currentAccount.username || '';
        document.getElementById('account-edit-email').value = currentAccount.email || '';
        document.getElementById('account-edit-hero').value = currentAccount.images?.hero || '';
        document.getElementById('account-edit-tiny').value = currentAccount.images?.tiny || '';
        document.getElementById('account-edit-thumbnail').value = currentAccount.images?.thumbnail || '';
        const message = document.getElementById('account-editor-message');
        message.textContent = '';
        message.hidden = true;
        document.getElementById('account-editor-dialog').showModal();
    }

    async function submitAccountEdit(event) {
        event.preventDefault();
        const form = event.currentTarget;
        if (!form.reportValidity()) return;
        const button = document.getElementById('account-editor-save');
        const message = document.getElementById('account-editor-message');
        button.disabled = true;
        button.textContent = 'Saving…';
        message.hidden = true;
        const values = {
            username: document.getElementById('account-edit-username').value.trim(),
            email: document.getElementById('account-edit-email').value.trim(),
            hero: document.getElementById('account-edit-hero').value.trim(),
            tiny: document.getElementById('account-edit-tiny').value.trim(),
            thumbnail: document.getElementById('account-edit-thumbnail').value.trim()
        };
        try {
            const base = '../api/v1/account/' + encodeURIComponent(accountId) + '/field/';
            const changes = [
                ['username', values.username, currentAccount.username || ''],
                ['email', values.email, currentAccount.email || ''],
                ['images_hero', values.hero, currentAccount.images?.hero || ''],
                ['images_tiny', values.tiny, currentAccount.images?.tiny || ''],
                ['images_thumbnail', values.thumbnail, currentAccount.images?.thumbnail || '']
            ];
            for (const [field, value, previous] of changes) {
                if (value !== previous) {
                    await request(base + field, { method: 'POST', body: JSON.stringify({ set: value }) });
                }
            }
            await loadAccount();
            document.getElementById('username').textContent = currentAccount.username || 'Directory user';
            document.getElementById('signed-in-as').textContent = currentAccount.username || '';
            document.getElementById('account-editor-dialog').close();
            setStatus('Account updated successfully.', 'success');
        } catch (error) {
            message.textContent = error.message;
            message.className = 'inline-message error';
            message.hidden = false;
        } finally {
            button.disabled = false;
            button.textContent = 'Save changes';
        }
    }

    async function deleteOwnAccount() {
        if (!window.confirm('Permanently delete your account? This also removes your access tokens, sponsored domains and their places, owned places, pending requests, and relationship references. This action cannot be undone.')) return;
        const button = document.getElementById('delete-account');
        button.disabled = true;
        try {
            await request('../api/v1/account/' + encodeURIComponent(accountId), { method: 'DELETE' });
            [TOKEN_KEY, 'overteAccountUser', 'overteAccountId', 'overteAccountRoles',
                'overteDashboardToken', 'overteDashboardUser', 'overteDashboardAccountId'].forEach((key) => sessionStorage.removeItem(key));
            window.location.replace('../login/');
        } catch (error) {
            setStatus(error.message, 'error');
            button.disabled = false;
        }
    }

    async function load() {
        if (!token) { fail('You are not signed in.'); return; }
        try {
            const profile = await request('../api/v1/user/profile');
            const user = profile.user || {};
            document.getElementById('username').textContent = user.username || 'Overte user';
            document.getElementById('signed-in-as').textContent = user.username || '';
            document.getElementById('admin-link').hidden = !JSON.parse(sessionStorage.getItem('overteAccountRoles') || '[]').includes('admin');
            await Promise.all([loadAccount(), loadDomains(), loadTokens(), loadPlaces()]);
            setStatus('You are signed in.');
        } catch (error) {
            fail(error.message);
        }
    }

    document.querySelectorAll('dialog').forEach(dialog => {
        dialog.addEventListener('click', event => {
            if (event.target === dialog) dialog.close();
        });
        dialog.addEventListener('cancel', () => {
            if (dialog.open) dialog.close();
        });
    });

    document.getElementById('edit-account').addEventListener('click', openAccountEditor);
    document.getElementById('delete-account').addEventListener('click', deleteOwnAccount);
    document.getElementById('account-editor-form').addEventListener('submit', submitAccountEdit);
    document.getElementById('account-editor-close').addEventListener('click', () => document.getElementById('account-editor-dialog').close());
    document.getElementById('account-editor-cancel').addEventListener('click', () => document.getElementById('account-editor-dialog').close());

    document.getElementById('generate-domain-token').addEventListener('click', async (event) => {
        const button = event.currentTarget;
        button.disabled = true;
        button.textContent = 'Generating…';
        try {
            const data = await request('../api/v1/token/new?scope=domain', { method: 'POST' });
            latestGeneratedToken = data.token || '';
            if (!latestGeneratedToken) throw new Error('The server did not return an access token.');
            document.getElementById('new-token-value').textContent = latestGeneratedToken;
            document.getElementById('new-token').hidden = false;
            await loadTokens();
        } catch (error) {
            showInline('token-copy-message', error.message, 'error');
        } finally {
            button.disabled = false;
            button.textContent = 'Generate domain access token';
        }
    });

    document.getElementById('copy-token').addEventListener('click', async () => {
        if (!latestGeneratedToken) return;
        try {
            await navigator.clipboard.writeText(latestGeneratedToken);
            showInline('token-copy-message', 'Token copied to clipboard.', 'success');
        } catch (_) {
            showInline('token-copy-message', 'Clipboard access is unavailable. Select and copy the token above.', 'error');
        }
    });

    document.getElementById('refresh-domains').addEventListener('click', async () => {
        const button = document.getElementById('refresh-domains');
        button.disabled = true;
        button.textContent = 'Refreshing…';
        try {
            await Promise.all([loadDomains(), loadPlaces()]);
        } catch (error) {
            setStatus(error.message, 'error');
        } finally {
            button.disabled = false;
            button.textContent = 'Refresh';
        }
    });

    // Domain registration and heartbeat happen in the Domain Server. Refresh
    // the account view periodically so a newly registered domain appears
    // without requiring the user to reload this page.
    window.setInterval(() => {
        loadDomains().catch(() => {});
        loadPlaces().catch(() => {});
    }, 30000);

    document.getElementById('add-place').addEventListener('click', async () => {
        try {
            if (!accountDomains.length) await loadDomains();
            openAddPlaceEditor();
        } catch (error) {
            setStatus(error.message, 'error');
        }
    });
    document.getElementById('place-editor-form').addEventListener('submit', submitAddPlace);
    document.getElementById('place-editor-cancel').addEventListener('click', () => document.getElementById('place-editor-dialog').close());
    document.getElementById('place-editor-cancel-bottom').addEventListener('click', () => document.getElementById('place-editor-dialog').close());
    document.getElementById('place-details-edit').addEventListener('click', () => {
        if (!selectedPlace) return;
        const dialog = document.getElementById('place-editor-dialog');
        const form = document.getElementById('place-editor-form');
        form.reset(); dialog.dataset.mode = 'edit';
        ['place-thumbnail', 'place-images', 'place-tags', 'place-maturity'].forEach((id) => {
            document.getElementById(id).closest('.place-editor-field').hidden = false;
        });
        document.getElementById('place-domain').closest('.place-editor-field').hidden = true;
        document.getElementById('place-domain').disabled = true;
        document.querySelector('#place-editor-dialog h2').textContent = 'Edit Place';
        document.getElementById('place-editor-submit').textContent = 'Save';
        document.getElementById('place-name').value = selectedPlace.name || '';
        document.getElementById('place-name').disabled = false;
        document.getElementById('place-thumbnail').value = selectedPlace.thumbnail || '';
        document.getElementById('place-description').value = selectedPlace.description || '';
        document.getElementById('place-images').value = (selectedPlace.images || []).join('\n');
        document.getElementById('place-tags').value = (selectedPlace.tags || []).join('\n');
        document.getElementById('place-maturity').value = selectedPlace.maturity || 'unrated';
        document.getElementById('place-visible-in-placelist').checked = selectedPlace.visibleInPlacelist !== false;
        const storedAddress = String(selectedPlace.address || selectedPlace.path || '');
        const addressStart = storedAddress.indexOf('://');
        const pathStart = storedAddress.indexOf('/', addressStart >= 0 ? addressStart + 3 : 0);
        document.getElementById('place-address').value = storedAddress.startsWith('/')
            ? storedAddress
            : (pathStart >= 0 ? storedAddress.slice(pathStart) : '/0,0,0/0,0,0,1');
        document.getElementById('place-details-dialog').close(); dialog.showModal();
    });
    document.getElementById('place-details-close').addEventListener('click', () => document.getElementById('place-details-dialog').close());
    document.getElementById('place-details-close-bottom').addEventListener('click', () => document.getElementById('place-details-dialog').close());
    document.getElementById('domain-details-close').addEventListener('click', () => document.getElementById('domain-details-dialog').close());
    document.getElementById('domain-details-close-bottom').addEventListener('click', () => document.getElementById('domain-details-dialog').close());

    document.getElementById('sign-out').addEventListener('click', () => {
        [TOKEN_KEY, 'overteAccountUser', 'overteAccountId', 'overteAccountRoles',
            'overteDashboardToken', 'overteDashboardUser', 'overteDashboardAccountId'].forEach((key) => sessionStorage.removeItem(key));
        window.location.replace('../login/');
    });

    load();
})();
