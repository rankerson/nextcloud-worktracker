(function () {
    'use strict';

    const appId = 'worktracker';
    const requestToken = OC.requestToken;
    const root = document.getElementById('worktracker-main-content');
    if (!root) return;
    const settingsScope = root.dataset.settingsScope || '';

    function translate(text) {
        return window.t ? t(appId, text) : text;
    }

    async function request(path, method = 'GET', body = null) {
        const options = {
            method,
            headers: {
                'Accept': 'application/json',
                'requesttoken': requestToken,
            },
        };
        if (body !== null) {
            options.headers['Content-Type'] = 'application/json';
            options.body = JSON.stringify(body);
        }

        const response = await fetch(OC.generateUrl('/apps/' + appId + '/api/' + path), options);
        const responseText = await response.text();
        let data = null;

        if (responseText !== '') {
            try {
                data = JSON.parse(responseText);
            } catch (error) {
                throw new Error('Ungültige Serverantwort (HTTP ' + response.status + ').');
            }
        }

        if (!response.ok) {
            throw new Error((data && data.error) || ('HTTP ' + response.status + ': ' + response.statusText));
        }
        if (data === null) throw new Error('Der Server hat eine leere Antwort gesendet.');
        return data;
    }

    function dateInputValue(date) {
        const local = new Date(date.getTime() - date.getTimezoneOffset() * 60000);
        return local.toISOString().slice(0, 10);
    }

    async function renderExport(container, fromDate, toDate) {
        const [fromYear, fromMonth, fromDay] = fromDate.split('-').map(Number);
        const [toYear, toMonth, toDay] = toDate.split('-').map(Number);
        const from = new Date(fromYear, fromMonth - 1, fromDay).getTime() / 1000;
        const to = new Date(toYear, toMonth - 1, toDay + 1).getTime() / 1000;
        if (!Number.isFinite(from) || !Number.isFinite(to) || to <= from) {
            throw new Error(translate('Please select a valid reporting period.'));
        }

        container.replaceChildren();
        const exports = document.createElement('div');
        exports.className = 'worktracker-controls';
        [
            ['CSV', 'csv'],
            ['Excel (.xlsx)', 'xlsx'],
        ].forEach(([label, format]) => {
            const link = document.createElement('a');
            link.className = 'worktracker-button';
            link.textContent = label;
            link.href = OC.generateUrl('/apps/' + appId + '/api/export.' + format
                + '?from=' + Math.floor(from) + '&to=' + Math.floor(to));
            link.setAttribute('download', 'worktracker.' + format);
            exports.append(link);
        });
        container.append(exports);
    }

    async function renderEntries(container, selectedDate, projects = []) {
        const [year, month, day] = selectedDate.split('-').map(Number);
        const from = new Date(year, month - 1, day).getTime() / 1000;
        const to = new Date(year, month - 1, day + 1).getTime() / 1000;
        if (!Number.isFinite(from) || !Number.isFinite(to) || to <= from) {
            throw new Error('Bitte ein gültiges Datum auswählen.');
        }

        const entries = await request('entries?from=' + Math.floor(from) + '&to=' + Math.floor(to));
        container.replaceChildren();

        const entriesHeader = document.createElement('div');
        entriesHeader.className = 'worktracker-entries-header';
        const addEntry = document.createElement('button');
        addEntry.type = 'button';
        addEntry.className = 'worktracker-button';
        addEntry.textContent = translate('Add time entry');
        entriesHeader.append(addEntry);
        container.append(entriesHeader);

        const entryList = document.createElement('div');
        entryList.className = 'worktracker-report-list';

        addEntry.addEventListener('click', () => {
            if (container.querySelector('.worktracker-entry-creator')) return;
            const editor = document.createElement('form');
            editor.className = 'worktracker-project-form worktracker-entry-editor worktracker-entry-creator';
            const heading = document.createElement('h4');
            heading.textContent = translate('Add a missed time interval');
            editor.append(heading);

            const addField = (labelText, name, type, value) => {
                const wrapper = document.createElement('label');
                wrapper.className = 'worktracker-field';
                const caption = document.createElement('span');
                caption.textContent = labelText;
                const input = document.createElement('input');
                input.type = type;
                if (type === 'datetime-local') input.step = '60';
                input.name = name;
                input.value = value;
                input.required = true;
                wrapper.append(caption, input);
                editor.append(wrapper);
                return input;
            };
            const typeWrapper = document.createElement('label');
            typeWrapper.className = 'worktracker-field';
            const typeCaption = document.createElement('span');
            typeCaption.textContent = translate('Entry type');
            const typeInput = document.createElement('select');
            typeInput.name = 'type';
            [
                ['work', translate('Working time')],
                ['pause', translate('Break')],
                ['project', translate('Project time')],
            ].forEach(([value, label]) => {
                const option = document.createElement('option');
                option.value = value;
                option.textContent = label;
                typeInput.append(option);
            });
            typeWrapper.append(typeCaption, typeInput);
            editor.append(typeWrapper);

            const startInput = addField(translate('Start'), 'start_ts', 'datetime-local', '');
            const endInput = addField(translate('End'), 'end_ts', 'datetime-local', '');

            const projectWrapper = document.createElement('label');
            projectWrapper.className = 'worktracker-field';
            const projectCaption = document.createElement('span');
            projectCaption.textContent = translate('Project');
            const projectInput = document.createElement('select');
            projectInput.name = 'project_id';
            projects.forEach(project => {
                const option = document.createElement('option');
                option.value = project.id;
                option.textContent = project.name;
                projectInput.append(option);
            });
            projectWrapper.append(projectCaption, projectInput);
            editor.append(projectWrapper);
            const syncProjectField = () => {
                projectWrapper.hidden = typeInput.value !== 'project';
                projectInput.required = typeInput.value === 'project';
            };
            typeInput.addEventListener('change', syncProjectField);
            syncProjectField();

            const buttons = document.createElement('div');
            buttons.className = 'worktracker-controls';
            const save = document.createElement('button');
            save.type = 'submit';
            save.className = 'worktracker-button';
            save.textContent = translate('Save');
            const cancel = document.createElement('button');
            cancel.type = 'button';
            cancel.className = 'worktracker-button';
            cancel.textContent = translate('Cancel');
            cancel.addEventListener('click', () => {
                editor.remove();
                addEntry.disabled = false;
            });
            buttons.append(save, cancel);
            editor.append(buttons);
            entriesHeader.after(editor);
            addEntry.disabled = true;

            editor.addEventListener('submit', async event => {
                event.preventDefault();
                save.disabled = true;
                try {
                    const startTs = Math.floor(new Date(startInput.value).getTime() / 1000);
                    const endTs = Math.floor(new Date(endInput.value).getTime() / 1000);
                    if (!Number.isFinite(startTs) || !Number.isFinite(endTs) || endTs <= startTs) {
                        throw new Error(translate('End must be after start.'));
                    }
                    const payload = { type: typeInput.value, start_ts: startTs, end_ts: endTs };
                    if (payload.type === 'project') {
                        payload.project_id = Number(projectInput.value);
                        if (!payload.project_id) throw new Error(translate('Please select a project.'));
                    }
                    await request('entries', 'POST', payload);
                    await renderEntries(container, selectedDate, projects);
                } catch (error) {
                    showMessage(error.message || translate('Could not create entry'), true);
                    save.disabled = false;
                }
            });
        });

        entries.forEach(entry => {
            const row = document.createElement('div');
            row.className = 'worktracker-report-row worktracker-entry-row';
            const details = document.createElement('div');
            details.className = 'worktracker-entry-details';
            const title = document.createElement('strong');
            const labels = {
                work: translate('Working time'),
                pause: translate('Break'),
                project: translate('Project time'),
            };
            title.textContent = (labels[entry.type] || entry.type)
                + (entry.project_name ? ' · ' + entry.project_name : '');
            const period = document.createElement('span');
            period.textContent = new Date(Number(entry.start_ts) * 1000).toLocaleString(undefined, { year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit' })
                + ' – ' + (entry.end_ts ? new Date(Number(entry.end_ts) * 1000).toLocaleString(undefined, { year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit' }) : translate('Running'));
            details.append(title, period);
            const actions = document.createElement('div');
            actions.className = 'worktracker-controls';
            const edit = document.createElement('button');
            edit.type = 'button';
            edit.className = 'worktracker-button';
            edit.textContent = translate('Edit');
            edit.addEventListener('click', () => {
                const editor = document.createElement('form');
                editor.className = 'worktracker-project-form worktracker-entry-editor';
                const heading = document.createElement('h4');
                heading.textContent = translate('Edit time entry');
                editor.append(heading);

                const localValue = timestamp => {
                    const date = new Date(Number(timestamp) * 1000);
                    return new Date(date.getTime() - date.getTimezoneOffset() * 60000).toISOString().slice(0, 16);
                };
                const addInput = (labelText, name, type, value) => {
                    const wrapper = document.createElement('label');
                    wrapper.className = 'worktracker-field';
                    const caption = document.createElement('span');
                    caption.textContent = labelText;
                    const input = document.createElement('input');
                    input.type = type;
                    if (type === 'datetime-local') input.step = '60';
                    input.name = name;
                    input.value = value;
                    input.required = true;
                    wrapper.append(caption, input);
                    editor.append(wrapper);
                    return input;
                };
                const start = addInput(translate('Start'), 'start', 'datetime-local', localValue(entry.start_ts));
                const end = addInput(translate('End'), 'end', 'datetime-local', entry.end_ts ? localValue(entry.end_ts) : '');
                if (!entry.end_ts) end.required = false;
                if (entry.type === 'project') {
                    const wrapper = document.createElement('label');
                    wrapper.className = 'worktracker-field';
                    const caption = document.createElement('span');
                    caption.textContent = translate('Project');
                    const projectInput = document.createElement('select');
                    projectInput.name = 'project_id';
                    projects.forEach(project => {
                        const option = document.createElement('option');
                        option.value = project.id;
                        option.textContent = project.name;
                        projectInput.append(option);
                    });
                    if (!projects.some(project => Number(project.id) === Number(entry.project_id))) {
                        const historical = document.createElement('option');
                        historical.value = entry.project_id;
                        historical.textContent = entry.project_name || translate('Historical project');
                        projectInput.append(historical);
                    }
                    projectInput.value = String(entry.project_id);
                    wrapper.append(caption, projectInput);
                    editor.append(wrapper);
                }
                const buttons = document.createElement('div');
                buttons.className = 'worktracker-controls';
                const save = document.createElement('button');
                save.type = 'submit';
                save.className = 'worktracker-button';
                save.textContent = translate('Save');
                const cancel = document.createElement('button');
                cancel.type = 'button';
                cancel.className = 'worktracker-button';
                cancel.textContent = translate('Cancel');
                cancel.addEventListener('click', () => editor.remove());
                buttons.append(save, cancel);
                editor.append(buttons);
                row.after(editor);
                edit.disabled = true;

                editor.addEventListener('submit', async event => {
                    event.preventDefault();
                    save.disabled = true;
                    try {
                        const startTs = Math.floor(new Date(start.value).getTime() / 1000);
                        const endTs = end.value ? Math.floor(new Date(end.value).getTime() / 1000) : null;
                        if (!Number.isFinite(startTs) || (endTs !== null && (!Number.isFinite(endTs) || endTs <= startTs))) {
                            throw new Error(translate('End must be after start.'));
                        }
                        if (endTs === null && entry.end_ts !== null) {
                            throw new Error('Nur ein bereits laufender Eintrag kann ohne Endzeit gespeichert werden.');
                        }
                        const payload = { start_ts: startTs, end_ts: endTs };
                        if (entry.type === 'project') {
                            payload.project_id = Number(editor.querySelector('[name="project_id"]').value);
                        }
                        await request('entries/' + encodeURIComponent(entry.type) + '/' + encodeURIComponent(entry.id), 'PUT', payload);
                        const verifyTo = (endTs === null ? Math.floor(Date.now() / 60000) * 60 : endTs) + 1;
                        const verifiedEntries = await request('entries?from=' + startTs + '&to=' + verifyTo);
                        const savedEntry = verifiedEntries.find(item => Number(item.id) === Number(entry.id) && item.type === entry.type);
                        if (!savedEntry
                            || Number(savedEntry.start_ts) !== startTs
                            || (endTs === null ? savedEntry.end_ts !== null : Number(savedEntry.end_ts) !== endTs)
                            || (entry.type === 'project' && Number(savedEntry.project_id) !== Number(payload.project_id))) {
                            throw new Error('Die gespeicherten Werte konnten nach dem Speichern nicht bestätigt werden.');
                        }
                        await renderEntries(container, selectedDate, projects);
                        showMessage('Eintrag erfolgreich gespeichert.');
                    } catch (error) {
                        showMessage(error.message || translate('Could not update entry'), true);
                        save.disabled = false;
                    }
                });
            });
            const remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'worktracker-button';
            remove.textContent = translate('Delete');
            remove.addEventListener('click', async () => {
                if (!window.confirm(translate('Delete this time entry permanently?'))) return;
                remove.disabled = true;
                try {
                    await request('entries/' + encodeURIComponent(entry.type) + '/' + encodeURIComponent(entry.id), 'DELETE');
                    await renderEntries(container, selectedDate, projects);
                    showMessage('Eintrag erfolgreich gelöscht.');
                } catch (error) {
                    showMessage(error.message || translate('Could not delete entry'), true);
                    remove.disabled = false;
                }
            });
            if (!entry.end_ts) {
                remove.disabled = true;
                remove.title = translate('A running interval cannot be deleted here.');
                edit.title = 'Laufenden Eintrag bearbeiten; die Zeit bleibt weiterhin offen.';
            }
            actions.append(edit, remove);
            row.append(details, actions);
            entryList.append(row);
        });
        if (entries.length === 0) {
            const empty = document.createElement('p');
            empty.className = 'worktracker-empty';
            empty.textContent = 'Keine Einträge für diesen Tag.';
            entryList.append(empty);
        }
        container.append(entryList);
        return entries;
    }

    function formatSeconds(value) {
        const seconds = Math.max(0, Number(value) || 0);
        const hours = Math.floor(seconds / 3600);
        const minutes = Math.floor((seconds % 3600) / 60);
        return [hours, minutes].map(value => String(value).padStart(2, '0')).join(':');
    }

    function makeButton(label, action, className = '') {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'worktracker-button ' + className;
        button.textContent = label;
        button.addEventListener('click', async () => {
            button.disabled = true;
            clearMessage();
            try {
                const shouldRender = await action();
                if (shouldRender !== false) await render();
            } catch (error) {
                showMessage(error.message || translate('Request failed'), true);
            } finally {
                button.disabled = false;
            }
        });
        return button;
    }

    function showMessage(message, isError = false) {
        let notice = root.querySelector('.worktracker-notice');
        if (!notice) {
            notice = document.createElement('div');
            notice.className = 'worktracker-notice';
            notice.setAttribute('role', 'status');
            root.prepend(notice);
        }
        notice.textContent = message;
        notice.classList.toggle('error', isError);
    }

    function clearMessage() {
        const notice = root.querySelector('.worktracker-notice');
        if (notice) notice.remove();
    }

    function section(title) {
        const element = document.createElement('section');
        element.className = 'worktracker-section';
        const heading = document.createElement('h2');
        heading.textContent = title;
        element.append(heading);
        return element;
    }

    function field(form, labelText, name, type = 'text', value = '') {
        const wrapper = document.createElement('label');
        wrapper.className = 'worktracker-field';
        const label = document.createElement('span');
        label.textContent = labelText;
        const input = type === 'textarea'
            ? document.createElement('textarea')
            : document.createElement('input');
        if (type !== 'textarea') input.type = type;
        input.name = name;
        input.value = value ?? '';
        if (name === 'name') input.required = true;
        wrapper.append(label, input);
        form.append(wrapper);
        return input;
    }

    function projectForm(project = null) {
        const form = document.createElement('form');
        form.className = 'worktracker-project-form';
        const heading = document.createElement('h3');
        heading.textContent = project ? translate('Edit project') : translate('New project');
        form.append(heading);

        field(form, translate('Project name'), 'name', 'text', project?.name || '');
        field(form, translate('Code'), 'code', 'text', project?.code || '');
        field(form, translate('WBS'), 'wbs', 'text', project?.wbs || '');
        field(form, translate('Description'), 'description', 'textarea', project?.description || '');
        field(form, translate('Valid from'), 'valid_from', 'date', project?.valid_from || '');
        field(form, translate('Valid until'), 'valid_until', 'date', project?.valid_until || '');
        if (settingsScope === 'personal') {
            field(form, translate('Share with user IDs (comma-separated)'), 'shared_with', 'text', (project?.shared_with || []).join(', '));
        }

        const actions = document.createElement('div');
        actions.className = 'worktracker-controls';
        const save = document.createElement('button');
        save.type = 'submit';
        save.className = 'worktracker-button';
        save.textContent = translate('Save project');
        const cancel = document.createElement('button');
        cancel.type = 'button';
        cancel.className = 'worktracker-button';
        cancel.textContent = translate('Cancel');
        cancel.addEventListener('click', () => render());
        actions.append(save, cancel);
        form.append(actions);

        form.addEventListener('submit', async event => {
            event.preventDefault();
            save.disabled = true;
            clearMessage();
            const payload = Object.fromEntries(new FormData(form).entries());
            payload.is_global = settingsScope === 'admin';
            if (settingsScope === 'personal') {
                payload.shared_with = payload.shared_with.split(',').map(value => value.trim()).filter(Boolean);
            }
            if (project) {
                payload.color = project.color;
                payload.sort_order = project.sort_order;
            }
            try {
                if (project) {
                    await request('projects/' + encodeURIComponent(project.id), 'PUT', payload);
                } else {
                    await request('projects', 'POST', payload);
                }
                await render();
            } catch (error) {
                showMessage(error.message || translate('Could not save project'), true);
                save.disabled = false;
            }
        });
        return form;
    }

    async function renderSettings() {
        root.replaceChildren();
        const group = section(settingsScope === 'admin' ? translate('Global projects') : translate('Personal projects'));
        const help = document.createElement('p');
        help.textContent = settingsScope === 'admin'
            ? translate('Global projects are available to all users. Only administrators can manage them.')
            : translate('Manage your own projects and optionally share them with specific Nextcloud users.');
        group.append(help);
        const add = makeButton(translate('New project'), () => {
            group.append(projectForm());
            return false;
        });
        group.append(add);
        root.append(group);
        const projects = await request('projects');
        for (const project of projects.filter(p => settingsScope === 'admin'
            ? Number(p.is_global) === 1 : Number(p.is_global) !== 1 && p.owner_uid === OC.currentUser)) {
            const row = document.createElement('div');
            row.className = 'worktracker-project';
            const name = document.createElement('strong');
            name.textContent = project.name + (Number(project.archived) ? ' (' + translate('Archived') + ')' : '');
            row.append(name);
            const buttons = document.createElement('div');
            buttons.className = 'worktracker-controls';
            buttons.append(makeButton(translate('Edit'), () => {
                group.append(projectForm(project));
                return false;
            }));
            if (!Number(project.archived)) {
                buttons.append(makeButton(translate('Archive'), async () => {
                    if (!window.confirm(translate('Archive this project? Historical time entries will be kept.'))) return false;
                    await request('projects/' + encodeURIComponent(project.id), 'DELETE');
                }));
            }
            row.append(buttons);
            group.append(row);
        }
    }

    async function render() {
        if (settingsScope) {
            try { await renderSettings(); } catch (error) { showMessage(error.message, true); }
            return;
        }
        root.replaceChildren();
        const loading = document.createElement('p');
        loading.className = 'worktracker-loading';
        loading.textContent = translate('Loading…');
        root.append(loading);

        try {
            const [status, projects] = await Promise.all([
                request('status'),
                request('projects'),
            ]);

            root.replaceChildren();

            const overview = document.createElement('section');
            overview.className = 'worktracker-section worktracker-overview';
            const dateNavigation = document.createElement('div');
            dateNavigation.className = 'worktracker-date-navigation';
            const dayInput = document.createElement('input');
            dayInput.type = 'date';
            dayInput.id = 'worktracker-day-picker';
            dayInput.name = 'selected_day';
            dayInput.setAttribute('aria-label', 'Tag auswählen');
            dayInput.value = dateInputValue(new Date());
            const shiftDay = (amount) => {
                const [year, month, day] = dayInput.value.split('-').map(Number);
                dayInput.value = dateInputValue(new Date(year, month - 1, day + amount));
                return refreshSelectedDay(dayInput.value);
            };
            const previousDay = document.createElement('button');
            previousDay.type = 'button';
            previousDay.className = 'worktracker-button worktracker-date-arrow';
            previousDay.textContent = '‹';
            previousDay.setAttribute('aria-label', 'Vorheriger Tag');
            const nextDay = document.createElement('button');
            nextDay.type = 'button';
            nextDay.className = 'worktracker-button worktracker-date-arrow';
            nextDay.textContent = '›';
            nextDay.setAttribute('aria-label', 'Nächster Tag');
            dateNavigation.append(previousDay, dayInput, nextDay);

            const daySummary = document.createElement('div');
            daySummary.className = 'worktracker-day-summary';

            const controls = document.createElement('div');
            controls.className = 'worktracker-controls';
            if (status.work_running) {
                controls.append(makeButton(translate('Stop work'), () => request('work/stop', 'POST')));
                if (status.pause_running) {
                    controls.append(makeButton(translate('End pause'), () => request('pause/stop', 'POST')));
                } else {
                    controls.append(makeButton(translate('Start pause'), () => request('pause/start', 'POST')));
                }
            } else {
                controls.append(makeButton(translate('Start work'), () => request('work/start', 'POST')));
            }
            overview.append(dateNavigation, daySummary, controls);
            root.append(overview);

            const projectTimeSection = section('Projektzeiten');
            const projectTimeList = document.createElement('div');
            projectTimeList.className = 'worktracker-report-list';
            projectTimeSection.append(projectTimeList);
            root.append(projectTimeSection);

            const formatClockTime = timestamp => new Date(timestamp * 1000).toLocaleTimeString([], {
                hour: '2-digit',
                minute: '2-digit',
            });
            const appendDayLine = (container, label, value, className = '') => {
                const row = document.createElement('div');
                row.className = 'worktracker-day-line ' + className;
                const name = document.createElement('strong');
                name.textContent = label;
                const time = document.createElement('span');
                time.textContent = value;
                row.append(name, time);
                container.append(row);
            };
            const roundQuarterHour = seconds => seconds <= 0 ? 0 : Math.floor((seconds + 450) / 900) * 900;
            const renderSelectedDay = async selectedDate => {
                const [year, month, day] = selectedDate.split('-').map(Number);
                const from = Math.floor(new Date(year, month - 1, day).getTime() / 1000);
                const to = Math.floor(new Date(year, month - 1, day + 1).getTime() / 1000);
                if (!Number.isFinite(from) || !Number.isFinite(to) || to <= from) {
                    throw new Error('Bitte ein gültiges Datum auswählen.');
                }
                const entries = await request('entries?from=' + from + '&to=' + to);
                const now = Math.floor(Date.now() / 60000) * 60;
                daySummary.replaceChildren();

                const workEntries = entries.filter(entry => entry.type === 'work');
                const workIntervals = workEntries.map(entry => ({
                    start: Math.max(from, Number(entry.start_ts)),
                    end: Math.min(to, Number(entry.end_ts ?? now)),
                    running: entry.end_ts === null,
                })).filter(interval => interval.end > interval.start || interval.running && interval.end === interval.start)
                    .sort((a, b) => a.start - b.start);
                if (workIntervals.length === 0) {
                    const empty = document.createElement('p');
                    empty.className = 'worktracker-empty';
                    empty.textContent = 'Keine Arbeitszeit für diesen Tag erfasst.';
                    daySummary.append(empty);
                } else {
                    const firstStart = workIntervals[0].start;
                    const running = workIntervals.some(interval => interval.running);
                    const lastEnd = Math.max(...workIntervals.map(interval => interval.end));
                    appendDayLine(daySummary, 'Arbeitszeit', formatClockTime(firstStart) + ' – ' + (running ? 'läuft' : formatClockTime(lastEnd)));
                }

                // Gaps between separate working-time intervals are not active pauses.
                // Merge overlapping intervals first so they cannot create negative or duplicate gaps.
                const interruptions = [];
                let coveredUntil = null;
                workIntervals.forEach(interval => {
                    if (coveredUntil !== null && interval.start > coveredUntil) {
                        interruptions.push({ start: coveredUntil, end: interval.start });
                    }
                    coveredUntil = coveredUntil === null ? interval.end : Math.max(coveredUntil, interval.end);
                });

                const pauses = entries.filter(entry => entry.type === 'pause');
                if (pauses.length === 0) {
                    const empty = document.createElement('p');
                    empty.className = 'worktracker-empty';
                    empty.textContent = 'Keine Pausen erfasst.';
                    daySummary.append(empty);
                } else {
                    pauses.forEach((pause, index) => {
                        const start = Math.max(from, Number(pause.start_ts));
                        const end = Math.min(to, Number(pause.end_ts ?? now));
                        appendDayLine(daySummary, 'Pause ' + (index + 1),
                            formatClockTime(start) + ' – ' + (pause.end_ts === null ? 'läuft' : formatClockTime(end)));
                    });
                }
                interruptions.forEach((interruption, index) => {
                    appendDayLine(daySummary, 'Arbeitsunterbrechung ' + (index + 1),
                        formatClockTime(interruption.start) + ' – ' + formatClockTime(interruption.end));
                });

                projectTimeList.replaceChildren();
                const projectTotals = new Map();
                entries.filter(entry => entry.type === 'project').forEach(entry => {
                    const start = Math.max(from, Number(entry.start_ts));
                    const end = Math.min(to, Number(entry.end_ts ?? now));
                    const seconds = Math.max(0, end - start);
                    const key = String(entry.project_id);
                    const current = projectTotals.get(key) || { name: entry.project_name || ('Projekt #' + key), seconds: 0 };
                    current.seconds += seconds;
                    projectTotals.set(key, current);
                });
                [...projectTotals.values()].sort((a, b) => b.seconds - a.seconds).forEach(project => {
                    const row = document.createElement('div');
                    row.className = 'worktracker-project-time-row';
                    const name = document.createElement('span');
                    name.textContent = project.name;
                    const duration = document.createElement('strong');
                    duration.className = 'worktracker-project-time-value';
                    duration.textContent = formatSeconds(project.seconds) + ' / ' + formatSeconds(roundQuarterHour(project.seconds));
                    duration.title = 'Tatsächlich / gerundet';
                    row.append(name, duration);
                    projectTimeList.append(row);
                });
                if (projectTimeList.children.length === 0) {
                    const empty = document.createElement('p');
                    empty.className = 'worktracker-empty';
                    empty.textContent = 'Keine Projektzeiten für diesen Tag erfasst.';
                    projectTimeList.append(empty);
                }
            };
            const navigateDay = async action => {
                previousDay.disabled = true;
                nextDay.disabled = true;
                dayInput.disabled = true;
                try {
                    await action();
                    clearMessage();
                } catch (error) {
                    showMessage(error.message || 'Der ausgewählte Tag konnte nicht geladen werden.', true);
                } finally {
                    previousDay.disabled = false;
                    nextDay.disabled = false;
                    dayInput.disabled = false;
                }
            };
            previousDay.addEventListener('click', () => navigateDay(() => shiftDay(-1)));
            nextDay.addEventListener('click', () => navigateDay(() => shiftDay(1)));
            dayInput.addEventListener('change', () => navigateDay(() => refreshSelectedDay(dayInput.value)));
            const refreshSelectedDay = async selectedDate => {
                await Promise.all([
                    renderSelectedDay(selectedDate),
                    renderEntries(entriesContent, selectedDate, projects),
                ]);
            };
            const projectSection = section(translate('Projects'));
            const settingsLink = document.createElement('a');
            settingsLink.className = 'worktracker-button';
            settingsLink.textContent = translate('Manage personal projects');
            settingsLink.href = OC.generateUrl('/settings/user/additional');
            projectSection.append(settingsLink);
            if (!Array.isArray(projects) || projects.length === 0) {
                const empty = document.createElement('p');
                empty.className = 'worktracker-empty';
                empty.textContent = translate('No projects available yet.');
                projectSection.append(empty);
            } else {
                const list = document.createElement('div');
                list.className = 'worktracker-project-list';
                projects.forEach(project => {
                    const row = document.createElement('div');
                    row.className = 'worktracker-project';
                    const details = document.createElement('div');
                    details.className = 'worktracker-project-details';
                    const name = document.createElement('strong');
                    name.textContent = project.name || '';
                    details.append(name);
                    if (project.code) {
                        const code = document.createElement('span');
                        code.textContent = project.code;
                        details.append(code);
                    }
                    if (project.description) {
                        const description = document.createElement('span');
                        description.textContent = project.description;
                        details.append(description);
                    }
                    row.append(details);

                    const actions = document.createElement('div');
                    actions.className = 'worktracker-controls';
                    const active = Number(status.active_project_id) === Number(project.id);
                    if (active) {
                        actions.append(makeButton(translate('Stop project'), () => request('projects/stop', 'POST')));
                    } else if (!Number(project.archived)) {
                        const start = makeButton(translate('Start'), () => request('projects/' + encodeURIComponent(project.id) + '/start', 'POST'));
                        actions.append(start);
                    }

                    row.append(actions);
                    list.append(row);
                });
                projectSection.append(list);
            }
            root.append(projectSection);

            const entriesSection = section('Einträge');
            const entriesContent = document.createElement('div');
            entriesSection.append(entriesContent);
            root.append(entriesSection);
            await refreshSelectedDay(dayInput.value);

            const reportSection = section('Export');
            const reportFilters = document.createElement('div');
            reportFilters.className = 'worktracker-report-filters';
            const fromLabel = document.createElement('label');
            fromLabel.className = 'worktracker-field';
            const fromCaption = document.createElement('span');
            fromCaption.textContent = translate('From');
            const fromInput = document.createElement('input');
            fromInput.type = 'date';
            fromInput.id = 'worktracker-report-from';
            fromInput.name = 'from';
            const today = new Date();
            fromInput.value = dateInputValue(new Date(today.getFullYear(), today.getMonth(), 1));
            fromLabel.append(fromCaption, fromInput);
            const toLabel = document.createElement('label');
            toLabel.className = 'worktracker-field';
            const toCaption = document.createElement('span');
            toCaption.textContent = translate('To');
            const toInput = document.createElement('input');
            toInput.type = 'date';
            toInput.id = 'worktracker-report-to';
            toInput.name = 'to';
            toInput.value = dateInputValue(new Date());
            toLabel.append(toCaption, toInput);
            reportFilters.append(fromLabel, toLabel);
            reportSection.append(reportFilters);
            const reportFeedback = document.createElement('p');
            reportFeedback.className = 'worktracker-report-feedback';
            reportFeedback.setAttribute('role', 'status');
            reportFeedback.setAttribute('aria-live', 'polite');
            reportFeedback.hidden = true;
            reportSection.append(reportFeedback);
            const reportContent = document.createElement('div');
            reportContent.className = 'worktracker-report-content';
            reportSection.append(reportContent);

            const runReport = async () => {
                reportFeedback.hidden = true;
                reportFeedback.textContent = '';
                try {
                    await renderExport(reportContent, fromInput.value, toInput.value);
                } catch (error) {
                    reportContent.replaceChildren();
                    reportFeedback.className = 'worktracker-notice error worktracker-report-feedback';
                    reportFeedback.textContent = error.message || translate('Could not load report');
                    reportFeedback.hidden = false;
                }
            };
            fromInput.addEventListener('change', runReport);
            toInput.addEventListener('change', runReport);

            root.append(reportSection);
            await runReport();

            const updated = document.createElement('p');
            updated.className = 'worktracker-updated';
            updated.textContent = translate('Last updated') + ': ' + new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
            root.append(updated);
        } catch (error) {
            root.replaceChildren();
            showMessage(error.message || translate('Could not load Work Tracker'), true);
            const retry = makeButton(translate('Retry'), render);
            root.append(retry);
        }
    }

    render();
})();
