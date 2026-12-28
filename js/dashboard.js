(function () {
    'use strict';

    const appId = 'worktracker';
    const requestToken = OC.requestToken;

    function request(path, method = 'GET', body = null) {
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
        return fetch(OC.generateUrl('/apps/' + appId + '/api/' + path), options)
            .then(async response => {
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
            });
    }

    function formatSeconds(seconds) {
        seconds = Math.max(0, Number(seconds) || 0);
        const hours = Math.floor(seconds / 3600);
        const minutes = Math.floor((seconds % 3600) / 60);
        return [hours, minutes].map(value => String(value).padStart(2, '0')).join(':');
    }

    function clockTime(timestamp) {
        return new Date(timestamp * 1000).toLocaleTimeString([], { hour: '2-digit', minute: '2-digit' });
    }

    function todayRange() {
        const now = new Date();
        const from = Math.floor(new Date(now.getFullYear(), now.getMonth(), now.getDate()).getTime() / 1000);
        const to = Math.floor(new Date(now.getFullYear(), now.getMonth(), now.getDate() + 1).getTime() / 1000);
        return { from, to };
    }

    function button(label, action, className) {
        const el = document.createElement('button');
        el.type = 'button';
        el.className = 'worktracker-button ' + (className || '');
        el.textContent = label;
        el.addEventListener('click', async () => {
            el.disabled = true;
            try {
                await action();
                await render();
            } catch (error) {
                OC.Notification.showTemporary(error.message || t(appId, 'Request failed'));
            } finally {
                el.disabled = false;
            }
        });
        return el;
    }

    async function render(root) {
        const target = root || document.querySelector('.worktracker-widget-content');
        if (!target) return;
        try {
            const range = todayRange();
            const [status, projects, entries] = await Promise.all([
                request('status'),
                request('projects'),
                request('entries?from=' + range.from + '&to=' + range.to),
            ]);
            target.replaceChildren();

            const work = document.createElement('div');
            work.className = 'worktracker-work';
            const heading = document.createElement('strong');
            heading.textContent = 'Arbeitszeit';
            work.append(heading);

            const now = Math.floor(Date.now() / 60000) * 60;
            const workEntries = entries.filter(entry => entry.type === 'work');
            const workIntervals = workEntries.map(entry => ({
                start: Math.max(range.from, Number(entry.start_ts)),
                end: Math.min(range.to, Number(entry.end_ts ?? now)),
                running: entry.end_ts === null,
            })).filter(interval => interval.end > interval.start || interval.running && interval.end === interval.start)
                .sort((a, b) => a.start - b.start);
            if (workIntervals.length === 0) {
                const empty = document.createElement('div');
                empty.className = 'worktracker-day-line';
                empty.textContent = 'Noch keine Arbeitszeit erfasst';
                work.append(empty);
            } else {
                const firstStart = workIntervals[0].start;
                const running = workIntervals.some(interval => interval.running);
                const lastEnd = Math.max(...workIntervals.map(interval => interval.end));
                const clock = document.createElement('div');
                clock.className = 'worktracker-clock';
                clock.textContent = clockTime(firstStart) + ' – ' + (running ? 'läuft' : clockTime(lastEnd));
                work.append(clock);
            }

            const pauses = entries.filter(entry => entry.type === 'pause');
            const interruptions = [];
            let coveredUntil = null;
            workIntervals.forEach(interval => {
                if (coveredUntil !== null && interval.start > coveredUntil) {
                    interruptions.push({ start: coveredUntil, end: interval.start });
                }
                coveredUntil = coveredUntil === null ? interval.end : Math.max(coveredUntil, interval.end);
            });

            const pauseList = document.createElement('div');
            pauseList.className = 'worktracker-dashboard-pauses';
            pauses.forEach((pause, index) => {
                const line = document.createElement('div');
                line.className = 'worktracker-day-line';
                line.textContent = 'Pause ' + (index + 1) + ': ' + clockTime(Math.max(range.from, Number(pause.start_ts)))
                    + ' – ' + (pause.end_ts === null ? 'läuft' : clockTime(Math.min(range.to, Number(pause.end_ts))));
                pauseList.append(line);
            });
            interruptions.forEach((interruption, index) => {
                const line = document.createElement('div');
                line.className = 'worktracker-day-line';
                line.textContent = 'Arbeitsunterbrechung ' + (index + 1) + ': '
                    + clockTime(interruption.start) + ' – ' + clockTime(interruption.end);
                pauseList.append(line);
            });
            if (pauseList.children.length > 0) {
                work.append(pauseList);
            } else {
                const noPause = document.createElement('small');
                noPause.className = 'worktracker-rounded';
                noPause.textContent = 'Keine Pausen oder Arbeitsunterbrechungen';
                work.append(noPause);
            }

            if (status.work_running) {
                work.append(button('Arbeitszeit beenden', () => request('work/stop', 'POST'), 'danger'));
                if (status.pause_running) {
                    work.append(button('Pause beenden', () => request('pause/stop', 'POST')));
                } else {
                    work.append(button('Pause starten', () => request('pause/start', 'POST')));
                }
            } else {
                work.append(button('Arbeitszeit starten', () => request('work/start', 'POST'), 'primary'));
            }
            const workHeading = work.querySelector('strong');
            const workClock = work.querySelector('.worktracker-clock');
            const workButtons = Array.from(work.querySelectorAll('.worktracker-button'));
            const workHeader = document.createElement('div');
            workHeader.className = 'worktracker-work-header';
            const workInfo = document.createElement('div');
            workInfo.className = 'worktracker-work-info';
            if (workHeading) workInfo.append(workHeading);
            if (workClock) workInfo.append(workClock);
            const workControls = document.createElement('div');
            workControls.className = 'worktracker-work-controls';
            workButtons.forEach(control => workControls.append(control));
            workHeader.append(workInfo, workControls);
            const secondary = Array.from(work.children);
            work.replaceChildren(workHeader, ...secondary);
            target.append(work);

            const projectHeading = document.createElement('h3');
            projectHeading.textContent = 'Projekte';
            target.append(projectHeading);
            projects.forEach(project => {
                const row = document.createElement('div');
                const active = Number(status.active_project_id) === Number(project.id);
                row.className = 'worktracker-project' + (active ? ' active' : '');
                const details = document.createElement('div');
                details.className = 'worktracker-project-details';
                const name = document.createElement('strong');
                name.textContent = project.name;
                const exact = Number((status.project_seconds || {})[project.id] || 0);
                const roundedSeconds = Number((status.project_rounded_seconds || {})[project.id] || 0);
                const duration = document.createElement('small');
                duration.textContent = formatSeconds(exact) + ' / ' + formatSeconds(roundedSeconds);
                duration.title = 'Exakt / gerundet';
                details.append(name, duration);
                row.append(details);
                if (active) {
                    row.append(button('Projekt stoppen', () => request('projects/stop', 'POST'), 'danger'));
                } else if (!Number(project.archived)) {
                    row.append(button('Start', () => request('projects/' + project.id + '/start', 'POST'), 'primary'));
                }
                target.append(row);
            });

            const appLink = document.createElement('a');
            appLink.className = 'worktracker-app-link';
            appLink.href = OC.generateUrl('/apps/worktracker/');
            appLink.textContent = 'Work Tracker öffnen';
            target.append(appLink);
        } catch (error) {
            target.textContent = error.message || 'Work Tracker konnte nicht geladen werden.';
        }
    }

    document.addEventListener('DOMContentLoaded', function () {
        if (window.OCA && OCA.Dashboard && OCA.Dashboard.register) {
            OCA.Dashboard.register('worktracker', function (el) {
                const root = document.createElement('div');
                root.className = 'worktracker-widget-content';
                el.append(root);
                render(root);
            });
        }
    });
})();
