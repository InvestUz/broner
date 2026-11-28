/*
 * Staff workspace: the day, tasks, results, and for managers and owners the
 * team and the money. The role only decides what is laid out; the API
 * decides again, on every call, what this person may see and do.
 */
import { createAdmin } from './admin.js';
import { api, clock, html, icon, money, stamp, t } from './lib.js';
import { countUp } from './motion.js';

const workspace = JSON.parse(document.getElementById('workspace-data').textContent);
const { org, role, membershipId, branchId } = workspace;
const base = `organizations/${org.slug}`;
const time = clock(org.timezone);
const manages = role !== 'employee';
const $ = (id) => document.getElementById(id);
const view = $('view');

const TAB_ICONS = { today: 'calendar', tasks: 'list-checks', results: 'trending-up', team: 'users', money: 'wallet', admin: 'sliders' };

const TABS = [
    ['today', t('Today')],
    ['tasks', t('Tasks')],
    ...(role === 'employee' ? [['results', t('My results')]] : []),
    ...(manages ? [['team', t('Team')], ['money', t('Money')]] : []),
    ...(role === 'owner' ? [['admin', t('Admin')]] : []),
];

const requestedTab = new URLSearchParams(window.location.search).get('tab');
const state = { tab: requestedTab === 'admin' && role === 'owner' ? 'admin' : 'today', date: time.dateKey(), payFor: null, reportFor: null, telegram: null, adminSecret: null, newBooking: false, moveFor: null, cancelFor: null, layout: window.matchMedia('(min-width: 1024px)').matches ? 'calendar' : 'list', focus: null };
let catalog = { branches: [], employees: [] };

const cash = (minor) => money(minor, org.currency);
const branchName = (id) => catalog.branches.find((b) => b.id === id)?.name ?? '—';
const employeeName = (id) => catalog.employees.find((e) => e.id === id)?.name ?? '—';
/** Employees this person may plan for: a branch manager only their branch. */
const myEmployees = () => catalog.employees.filter((e) => role === 'owner' || !branchId || e.branch_id === branchId);

function flash(message, tone = 'good') {
    const notice = $('notice');
    notice.textContent = message;
    notice.className = `notice notice-${tone}`;
    notice.hidden = false;
}

/** "150000" or "150000.5" in whole currency -> integer minor units, without floating point. */
function toMinor(text) {
    const match = text.trim().replace(/\s/g, '').replace(',', '.').match(/^(\d+)(?:\.(\d{1,2}))?$/);
    if (!match) throw new Error(t('Enter the amount as a number, for example 150000.'));
    return Number(match[1]) * 100 + Number((match[2] ?? '').padEnd(2, '0'));
}

const empty = (text) => html`<p class="text-muted">${text}</p>`;
/** The section heading: a small line above, the title, a line under it, and actions on the right. */
const pageHead = (title, { kicker = '', sub = '', actions = '' } = {}) => html`
    <header class="page-head">
        <div class="grid gap-1">${kicker && html`<span class="eyebrow">${kicker}</span>`}<h1>${title}</h1>${sub && html`<p class="text-lg text-muted">${sub}</p>`}</div>
        ${actions && html`<div class="flex flex-wrap items-center gap-2">${actions}</div>`}
    </header>`;
const initials = (name) => (name ?? '?').split(/\s+/).filter(Boolean).slice(0, 2).map((part) => part[0].toUpperCase()).join('');
const stat = (label, value, note = '') => html`
    <div class="stat"><span class="label">${label}</span><span class="stat-value">${value}</span>${note && html`<span class="label">${note}</span>`}</div>`;
/** Minutes since local midnight of an instant, in the business's time zone. */
const minuteOfDay = (iso) => {
    const [h, m] = time.time(iso).split(':').map(Number);
    return h * 60 + m;
};
const shiftDay = (key, days) => new Date(new Date(`${key}T12:00:00Z`).getTime() + days * 86_400_000).toISOString().slice(0, 10);
const panel = (title, body, extra = '') => html`
    <section class="panel grid gap-4">
        <div class="flex flex-wrap items-center justify-between gap-3"><h2>${title}</h2>${extra}</div>
        ${body}
    </section>`;

// ---- Today ---------------------------------------------------------------

function visitRow(visit, deciding) {
    const paying = state.payFor === visit.reference;
    const changeable = !deciding && ['pending', 'confirmed'].includes(visit.status) && new Date(visit.starts_at) > new Date();
    return html`
        <li id="visit-${visit.reference}" class="grid gap-3 rounded-lg border-t border-line pt-3 first:border-0 first:pt-0 ${state.focus === visit.reference ? 'visit-focus' : ''}">
            <div class="grid grid-cols-[4.5rem_minmax(0,1fr)] gap-x-4 gap-y-1 md:grid-cols-[4.5rem_minmax(0,1fr)_minmax(0,1.2fr)_minmax(0,1fr)_auto] md:items-center">
                <div class="grid md:row-auto">
                    <span class="text-lg font-semibold tabular-nums">${time.time(visit.starts_at)}</span>
                    ${deciding && html`<span class="label">${time.day(visit.starts_at)}</span>`}
                </div>
                <span class="font-semibold">${visit.service}</span>
                <span class="col-start-2 grid md:col-start-auto">
                    <span class="font-medium">${visit.customer.name}</span>
                    ${visit.customer.phone && html`<a class="text-muted tabular-nums" href="tel:${visit.customer.phone}">${visit.customer.phone}</a>`}
                </span>
                <span class="col-start-2 text-muted md:col-start-auto">${manages ? html`${visit.employee ?? t('Unassigned')}<br class="max-md:hidden"><span class="md:hidden"> · </span>${branchName(visit.branch_id)}` : ''}</span>
                <div class="col-start-2 flex flex-wrap items-center gap-2 md:col-start-auto md:justify-end">${stamp(visit.status)}${stamp(visit.payment_status)}</div>
            </div>
            <div class="flex flex-wrap items-center gap-x-4 gap-y-2 md:pl-[5.5rem]">
                ${deciding && html`
                    <button class="btn btn-small btn-primary" data-action="decide" data-ref="${visit.reference}" data-decision="approve">${t("Approve")}</button>
                    <button class="btn btn-small btn-danger" data-action="decide" data-ref="${visit.reference}" data-decision="reject">${t("Reject")}</button>`}
                ${!deciding && visit.status === 'confirmed' && html`
                    <button class="btn btn-small" data-action="complete" data-ref="${visit.reference}">${t("Mark as completed")}</button>`}
                ${!deciding && visit.outstanding_minor > 0 && !paying && html`
                    <button class="btn btn-small" data-action="pay-open" data-ref="${visit.reference}">${t('Record payment · :amount due', { amount: cash(visit.outstanding_minor) })}</button>`}
                ${changeable && state.moveFor !== visit.reference && state.cancelFor !== visit.reference && html`
                    <button class="link" data-action="move-open" data-ref="${visit.reference}">${t('Move')}</button>
                    <button class="link link-danger" data-action="cancel-ask" data-ref="${visit.reference}">${t('Cancel')}</button>`}
            </div>
            ${state.cancelFor === visit.reference && html`
                <div class="flex flex-wrap items-center gap-2">
                    <span class="text-sm">${t('Cancel this booking? The time will be offered to other customers.')}</span>
                    <button class="btn btn-small btn-danger" data-action="cancel-yes" data-ref="${visit.reference}">${t('Cancel booking')}</button>
                    <button class="btn btn-small" data-action="cancel-no">${t('Keep booking')}</button>
                </div>`}
            ${state.moveFor === visit.reference && html`
                <form class="grid items-end gap-3 sm:grid-cols-[1fr_1fr_auto_auto]" data-form="move" data-ref="${visit.reference}" data-slots data-branch="${visit.branch_id}">
                    <input type="hidden" name="employee" value="${visit.employee_id}">
                    <input type="hidden" name="service" value="${visit.service_id}">
                    <label class="field">${t('Day')}<input type="date" name="day" min="${time.dateKey()}" value="${time.dateKey(new Date(visit.starts_at))}" required></label>
                    <label class="field">${t('New time')}<select name="starts_at" required></select></label>
                    <button class="btn btn-primary">${t('Move booking')}</button>
                    <button type="button" class="btn" data-action="move-close">${t('Close')}</button>
                </form>`}
            ${paying && html`
                <form class="grid items-end gap-3 sm:grid-cols-[1fr_1fr_auto_auto]" data-form="pay" data-ref="${visit.reference}">
                    <label class="field">${t('Amount received, :currency', { currency: org.currency })}
                        <input name="amount" inputmode="decimal" value="${visit.outstanding_minor / 100}" required></label>
                    <label class="field">${t("How it was paid")}
                        <select name="method"><option value="cash">${t("Cash")}</option><option value="card_terminal">${t("Card terminal")}</option><option value="bank_transfer">${t("Bank transfer")}</option></select></label>
                    <button class="btn btn-primary">${t("Record payment")}</button>
                    <button type="button" class="btn" data-action="pay-close">${t("Close")}</button>
                </form>`}
        </li>`;
}

/** Who appears on the day's schedule: the people this person plans for, plus anyone with a visit that day. */
function dayPeople(visits) {
    const people = role === 'employee' ? catalog.employees.filter((e) => e.id === membershipId) : [...myEmployees()];
    visits.forEach((v) => {
        if (!people.some((p) => p.id === v.employee_id)) people.push({ id: v.employee_id, name: v.employee ?? t('Unassigned'), branch_id: v.branch_id });
    });
    return people;
}

const hoursOf = (branch) => {
    const toMinute = (hhmm, fallback) => (hhmm ? Number(hhmm.slice(0, 2)) * 60 + Number(hhmm.slice(3, 5)) : fallback);
    return [toMinute(branch?.opens_at, 9 * 60), toMinute(branch?.closes_at, 18 * 60)];
};

/** A small clock whose hands point at a time of day. */
function miniClock(minuteOfTheDay) {
    const minute = minuteOfTheDay % 60;
    const hour = (minuteOfTheDay / 60) % 12;
    const hand = (turn, length, width) => {
        const angle = turn * Math.PI * 2;
        return html`<line x1="50" y1="50" x2="${(50 + Math.sin(angle) * length).toFixed(1)}" y2="${(50 - Math.cos(angle) * length).toFixed(1)}" stroke-width="${width}" />`;
    };
    return html`<svg class="mini-clock" viewBox="0 0 100 100" aria-hidden="true">
        <circle cx="50" cy="52" r="44" class="mini-clock-shadow" />
        <circle cx="50" cy="50" r="44" class="mini-clock-rim" />
        <circle cx="50" cy="50" r="35" class="mini-clock-face" />
        ${Array.from({ length: 12 }, (_, i) => {
            const a = (i / 12) * Math.PI * 2;
            const inner = i % 3 === 0 ? 24 : 27;
            return html`<line class="mini-clock-tick" x1="${(50 + Math.sin(a) * inner).toFixed(1)}" y1="${(50 - Math.cos(a) * inner).toFixed(1)}" x2="${(50 + Math.sin(a) * 30).toFixed(1)}" y2="${(50 - Math.cos(a) * 30).toFixed(1)}" />`;
        })}
        <g class="mini-clock-hands">${hand(hour / 12, 17, 5)}${hand(minute / 60, 25, 3.5)}</g>
        <circle cx="50" cy="50" r="4" class="mini-clock-pin" />
    </svg>`;
}

/** Takings, occupancy, what waits for a decision, and the next visit: the day at a glance. */
function dayBento(day) {
    const live = day.appointments.filter((v) => v.status !== 'cancelled');
    const expected = live.reduce((sum, v) => sum + v.total_minor, 0);
    const taken = live.reduce((sum, v) => sum + (v.total_minor - v.outstanding_minor), 0);

    // Occupancy: booked minutes against each person's opening hours that day.
    const people = dayPeople(day.appointments);
    const capacity = people.reduce((sum, p) => {
        const [opens, closes] = hoursOf(catalog.branches.find((b) => b.id === p.branch_id) ?? catalog.branches[0]);
        return sum + Math.max(closes - opens, 0);
    }, 0);
    const booked = live.reduce((sum, v) => sum + Math.max((minuteOfDay(v.ends_at) || 24 * 60) - minuteOfDay(v.starts_at), 0), 0);
    const occupancy = capacity ? Math.min(Math.round((booked / capacity) * 100), 100) : 0;
    const ARC = 157.08; // half a circle of radius 50

    const isToday = state.date === time.dateKey();
    const nowIso = new Date().toISOString();
    const upcoming = live.filter((v) => ['pending', 'confirmed'].includes(v.status) && (!isToday || v.starts_at > nowIso));
    const next = upcoming.sort((a, b) => a.starts_at.localeCompare(b.starts_at))[0];

    return html`<div class="grid gap-4 md:grid-cols-2 xl:grid-cols-4">
        <section class="panel grid content-start gap-3">
            <h2>${t('Takings')}</h2>
            <span class="stat-value">${cash(expected)}</span>
            <div class="meter" role="img" aria-label="${t('paid so far')} ${cash(taken)}"><span style="width: ${expected ? Math.round((taken / expected) * 100) : 0}%"></span></div>
            <span class="text-muted">${cash(taken)} ${t('paid so far')}</span>
        </section>

        <section class="panel grid content-start gap-2">
            <h2>${t('Occupancy')}</h2>
            <svg class="gauge" viewBox="0 0 120 70" role="img" aria-label="${occupancy}%">
                <path d="M10 62 A50 50 0 0 1 110 62" class="gauge-track" />
                <path d="M10 62 A50 50 0 0 1 110 62" class="gauge-fill" style="stroke-dasharray: ${(occupancy / 100) * ARC} ${ARC}" />
            </svg>
            <span class="stat-value -mt-10 text-center">${occupancy}%</span>
            <span class="text-center text-muted">${t('of working hours booked')}</span>
        </section>

        <section class="panel grid content-start gap-3">
            <div class="flex items-center justify-between gap-3"><h2>${t('Waiting')}</h2>${day.awaiting_approval.length > 0 && html`<span class="count">${day.awaiting_approval.length}</span>`}</div>
            ${day.awaiting_approval.length
                ? html`<ul class="grid gap-3">${day.awaiting_approval.slice(0, 3).map((v) => html`
                    <li class="flex items-center gap-3">
                        <span class="person">${initials(v.customer.name)}</span>
                        <span class="grid min-w-0 grow leading-tight"><span class="truncate font-semibold">${v.customer.name}</span><span class="label truncate">${v.service} · ${time.day(v.starts_at)} ${time.time(v.starts_at)}</span></span>
                        <button class="round-btn round-btn-yes" data-action="decide" data-ref="${v.reference}" data-decision="approve" aria-label="${t('Approve')}">${icon('check')}</button>
                        <button class="round-btn" data-action="decide" data-ref="${v.reference}" data-decision="reject" aria-label="${t('Reject')}">×</button>
                    </li>`)}</ul>`
                : empty(t('Nothing is waiting for you.'))}
        </section>

        <section class="panel grid content-start justify-items-center gap-2 text-center">
            ${miniClock(next ? minuteOfDay(next.starts_at) : minuteOfDay(nowIso))}
            <h2>${t('Next visit')}</h2>
            ${next
                ? html`<span class="pill-accent">${time.time(next.starts_at)} · ${next.customer.name}</span><span class="label">${next.service}${manages && next.employee ? ` · ${next.employee}` : ''}</span>`
                : empty(t('No more visits today.'))}
        </section>
    </div>`;
}

/**
 * The chosen day as a timeline: one row per specialist, hours running left to
 * right, each visit a soft block coloured by its service. A block opens the
 * visit in the list.
 */
function dayTimeline(visits) {
    const people = dayPeople(visits);
    if (!people.length) return empty(t('Add a service and an employee in Admin before taking bookings.'));

    const branches = catalog.branches.length ? catalog.branches : [null];
    let first = Math.floor(Math.min(...branches.map((b) => hoursOf(b)[0])) / 60);
    let last = Math.ceil(Math.max(...branches.map((b) => hoursOf(b)[1])) / 60);
    visits.forEach((v) => {
        first = Math.min(first, Math.floor(minuteOfDay(v.starts_at) / 60));
        last = Math.max(last, Math.ceil(minuteOfDay(v.ends_at) / 60) || 24);
    });
    if (last <= first) last = first + 1;

    const HOUR = 140; // px for one hour
    const left = (minute) => ((minute - first * 60) / 60) * HOUR;
    const width = (last - first) * HOUR;
    const hours = Array.from({ length: last - first + 1 }, (_, i) => first + i);
    const now = minuteOfDay(new Date().toISOString());
    const showNow = state.date === time.dateKey() && now >= first * 60 && now <= last * 60;
    const TONES = ['orange', 'violet', 'teal'];
    let order = 0;

    return html`<div class="tl-scroll">
        <div class="tl" style="--hour: ${HOUR}px; width: calc(var(--tl-person) + ${width}px)">
            <div class="tl-hours" style="width: ${width}px">${hours.map((h) => html`<span style="left: ${(h - first) * HOUR}px">${String(h).padStart(2, '0')}:00</span>`)}</div>
            ${people.map((p) => html`<div class="tl-row">
                <div class="tl-person"><span class="person">${initials(p.name)}</span><span class="truncate">${p.name}</span></div>
                <div class="tl-track" style="width: ${width}px">
                    ${visits.filter((v) => v.employee_id === p.id).map((v) => {
                        const start = minuteOfDay(v.starts_at);
                        const span = Math.max(left(minuteOfDay(v.ends_at) || 24 * 60) - left(start) - 4, 40);
                        return html`<button type="button" class="tl-event" data-action="visit-focus" data-ref="${v.reference}" data-status="${v.status}" data-tone="${TONES[v.service_id % TONES.length]}" title="${time.time(v.starts_at)}–${time.time(v.ends_at)} · ${v.service} · ${v.customer.name}" style="left: ${left(start) + 2}px; width: ${span}px; --i: ${order++}">
                            <span class="tabular-nums">${time.time(v.starts_at)}</span>
                            <span class="truncate font-semibold">${v.customer.name}</span>
                        </button>`;
                    })}
                </div>
            </div>`)}
            ${showNow && html`<div class="tl-now" style="left: calc(var(--tl-person) + ${left(now)}px)" aria-hidden="true"></div>`}
        </div>
    </div>`;
}

async function todayView() {
    const [day, shifts, attendance] = await Promise.all([
        api(`${base}/appointments`, { query: { date: state.date } }),
        api(`${base}/me/shifts`),
        manages ? api(`${base}/attendance/today`) : null,
    ]);

    // An employee books for themselves; a manager or owner for anyone they plan for.
    const bookable = role === 'employee' ? catalog.employees.filter((e) => e.id === membershipId) : myEmployees();

    const isToday = state.date === time.dateKey();
    const firstName = (workspace.userName ?? '').split(/\s+/)[0];
    const hour = Number(time.time(new Date().toISOString()).slice(0, 2));
    const greeting = hour < 12 ? 'Good morning, :name.' : hour < 18 ? 'Good afternoon, :name.' : 'Good evening, :name.';
    const counts = {
        visits: day.appointments.filter((v) => v.status !== 'cancelled').length,
        waiting: day.awaiting_approval.length,
    };
    const head = pageHead(isToday ? t(greeting, { name: firstName }) : time.longDay(`${state.date}T12:00:00Z`), {
        kicker: isToday ? time.longDay(`${state.date}T12:00:00Z`) : '',
        sub: counts.waiting
            ? t(isToday ? ':visits visits today, :waiting waiting for approval.' : ':visits visits on this day, :waiting waiting for approval.', counts)
            : t(isToday ? ':visits visits today.' : ':visits visits on this day.', counts),
        actions: html`
            <div class="flex items-center gap-1">
                <button class="btn btn-small" data-action="day-shift" data-days="-1" aria-label="${t('Previous day')}">‹</button>
                <button class="btn btn-small" data-action="day-today" ${isToday ? 'disabled' : ''}>${t('Today')}</button>
                <button class="btn btn-small" data-action="day-shift" data-days="1" aria-label="${t('Next day')}">›</button>
            </div>
            <label class="field"><span class="sr-only">${t('Day')}</span><input type="date" id="visit-date" value="${state.date}" class="!min-h-10"></label>
            <button class="btn btn-small btn-primary" data-action="new-booking">${icon('plus')}${t('New booking')}</button>`,
    });
    const seg = html`<div class="seg" role="group" aria-label="${t('View')}">
        <button type="button" data-action="layout" data-layout="calendar" aria-pressed="${String(state.layout === 'calendar')}">${icon('calendar')}${t('Calendar')}</button>
        <button type="button" data-action="layout" data-layout="list" aria-pressed="${String(state.layout === 'list')}">${icon('list-checks')}${t('List')}</button>
    </div>`;

    return html`
        ${head}

        ${state.newBooking && panel(t('New booking'), bookable.length && catalog.services.length
            ? html`<form class="grid gap-3 sm:grid-cols-2" data-form="new-booking" data-slots>
                    <label class="field">${t('Customer name')}<input name="name" maxlength="120" autocomplete="off" required></label>
                    <label class="field">${t('Phone')}<input name="phone" type="tel" inputmode="tel" placeholder="+998901234567" autocomplete="off" required></label>
                    <label class="field">${t('Service')}<select name="service">${catalog.services.map((sv) => html`<option value="${sv.id}">${sv.name} · ${sv.duration_minutes} ${t('min')}</option>`)}</select></label>
                    <label class="field">${t('Employee')}<select name="employee">${bookable.map((e) => html`<option value="${e.id}">${e.name}</option>`)}</select></label>
                    <label class="field">${t('Day')}<input type="date" name="day" min="${time.dateKey()}" value="${state.date < time.dateKey() ? time.dateKey() : state.date}" required></label>
                    <label class="field">${t('Time')}<select name="starts_at" required></select></label>
                    <div class="flex gap-2 sm:col-span-2">
                        <button class="btn btn-primary">${t('Save booking')}</button>
                        <button type="button" class="btn" data-action="new-booking">${t('Close')}</button>
                    </div>
                </form>`
            : empty(t('Add a service and an employee in Admin before taking bookings.')))}

        ${panel(
            isToday ? t('Visits today') : t('Visits'),
            state.layout === 'calendar'
                ? dayTimeline(day.appointments)
                : day.appointments.length
                ? html`<div class="hidden gap-x-4 border-b border-line pb-2 md:grid grid-cols-[4.5rem_minmax(0,1fr)_minmax(0,1.2fr)_minmax(0,1fr)_auto] label md:grid">
                        <span>${t('Time')}</span><span>${t('Service')}</span><span>${t('Customer')}</span><span>${manages ? t('Employee') : ''}</span><span class="text-right">${t('State')}</span>
                    </div>
                    <ul class="grid gap-3">${day.appointments.map((v) => visitRow(v, false))}</ul>`
                : empty(t('No visits on this day.')),
            seg,
        )}

        ${dayBento(day)}

        <div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
            ${panel(t('My attendance'), html`
                <div class="flex flex-wrap gap-2">
                    <button class="btn" data-action="check-in">${t("Check in")}</button>
                    <button class="btn" data-action="check-out">${t("Check out")}</button>
                </div>
                <div>
                    <h3 class="label pb-2">${t("My shifts, next 7 days")}</h3>
                    ${shifts.shifts.length
                        ? html`<ul class="grid gap-1 tabular-nums text-sm">${shifts.shifts.map((s) => html`<li>${time.day(s.starts_at)} · ${time.time(s.starts_at)}–${time.time(s.ends_at)} · ${branchName(s.branch_id)}</li>`)}</ul>`
                        : empty(t('No shifts planned.'))}
                </div>`)}

            ${panel(t('Telegram'), html`
                <p class="text-muted">${t("Get your visits, tasks and alerts in Telegram. The link works once and for 10 minutes.")}</p>
                ${state.telegram && (state.telegram.deep_link
                    ? html`<a class="btn btn-primary" href="${state.telegram.deep_link}" target="_blank" rel="noopener">${t("Open Telegram to finish")}</a>`
                    : html`<p class="notice">${t("This business has no Telegram bot connected yet.")}</p>`)}
                <div class="flex flex-wrap gap-2">
                    <button class="btn" data-action="telegram-link">${state.telegram ? t('Make a new link') : t('Connect Telegram')}</button>
                    <button class="btn btn-danger" data-action="telegram-unlink">${t("Disconnect")}</button>
                </div>`)}
        </div>

        ${manages && html`<div class="grid grid-cols-1 gap-6 lg:grid-cols-2">
            ${panel(t('Team today'), attendance.rows.length
                ? html`<div class="overflow-x-auto"><table class="rows">
                        <thead><tr><th>${t("Shift")}</th><th>${t("Employee")}</th><th>${t("Place")}</th><th>${t("State")}</th></tr></thead>
                        <tbody>${attendance.rows.map((r) => html`<tr>
                            <td class="tabular-nums">${time.time(r.starts_at)}</td><td>${r.employee}</td><td>${branchName(r.branch_id)}</td>
                            <td>${stamp(r.state)}${r.state === 'late' ? ` ${r.late_minutes} ${t('min')}` : ''}</td></tr>`)}</tbody>
                    </table></div>`
                : empty(t('No shifts are planned for today.')))}

            ${panel(t('Plan a shift'), myEmployees().length
                ? html`<form class="grid gap-3 sm:grid-cols-2" data-form="shift">
                        <label class="field sm:col-span-2">${t("Employee")}
                            <select name="employee" required>${myEmployees().map((e) => html`<option value="${e.id}">${e.name}</option>`)}</select></label>
                        <label class="field sm:col-span-2">${t("Day")}<input type="date" name="day" min="${time.dateKey()}" value="${time.dateKey()}" required></label>
                        <label class="field">${t("From")}<input type="time" name="from" value="09:00" required></label>
                        <label class="field">${t("To")}<input type="time" name="to" value="18:00" required></label>
                        <button class="btn sm:col-span-2">${t("Plan shift")}</button>
                    </form>`
                : empty(t('There are no employees to plan for yet.')))}
        </div>`}`;
}

// ---- Tasks ---------------------------------------------------------------

async function tasksView() {
    const { tasks } = await api(`${base}/tasks`);
    const row = (task) => {
        const mine = task.assignee_membership_id === membershipId;
        return html`
            <li class="grid gap-3 border-t border-line pt-3 first:border-0 first:pt-0">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div class="grid gap-0.5">
                        <span class="font-semibold">${task.title}</span>
                        ${task.description && html`<span class="text-sm">${task.description}</span>`}
                        <span class="text-sm ${task.overdue ? 'font-semibold text-rose' : 'text-muted'}">
                            ${task.overdue ? t('Overdue since') : t('Due')} ${time.day(task.due_at)} ${time.time(task.due_at)}${mine ? '' : ` · ${employeeName(task.assignee_membership_id)}`}
                        </span>
                    </div>
                    ${stamp(task.status)}
                </div>
                <div class="flex flex-wrap gap-2">
                    ${mine && task.status === 'assigned' && html`<button class="btn btn-small" data-action="task" data-id="${task.id}" data-status="in_progress">${t("Start")}</button>`}
                    ${mine && html`<button class="btn btn-small btn-primary" data-action="task" data-id="${task.id}" data-status="done">${t("Mark as done")}</button>`}
                    ${mine && state.reportFor !== task.id && html`<button class="btn btn-small" data-action="report-open" data-id="${task.id}">${t("Write a report")}</button>`}
                    ${manages && html`<button class="btn btn-small btn-danger" data-action="task" data-id="${task.id}" data-status="cancelled">${t("Cancel task")}</button>`}
                </div>
                ${state.reportFor === task.id && html`
                    <form class="grid gap-3" data-form="report" data-id="${task.id}">
                        <label class="field">${t("Report")}<textarea name="text" rows="3" maxlength="5000" required></textarea></label>
                        <div class="flex gap-2"><button class="btn btn-primary">${t("Send report")}</button><button type="button" class="btn" data-action="report-close">${t("Close")}</button></div>
                    </form>`}
            </li>`;
    };

    return html`
        ${pageHead(t('Tasks'))}
        ${panel(t('Open tasks'), tasks.length ? html`<ul class="grid gap-3">${tasks.map(row)}</ul>` : empty(t('Nothing to do right now.')))}
        ${manages && panel(t('Give a task'), myEmployees().length
            ? html`<form class="grid gap-3 sm:grid-cols-2" data-form="assign">
                    <label class="field">${t("Employee")}
                        <select name="employee" required>${myEmployees().map((e) => html`<option value="${e.id}">${e.name}</option>`)}</select></label>
                    <label class="field">${t("Due")}<input type="datetime-local" name="due" required></label>
                    <label class="field sm:col-span-2">${t("What needs doing")}<input name="title" maxlength="255" required></label>
                    <label class="field sm:col-span-2">${t('Details (optional)')}<textarea name="description" rows="2" maxlength="5000"></textarea></label>
                    <button class="btn btn-primary sm:col-span-2">${t("Give task")}</button>
                </form>`
            : empty(t('There are no employees to give tasks to yet.')))}`;
}

// ---- Results, team, money ------------------------------------------------

const rating = (row) => (row.rating_count ? `${(row.rating_avg_x100 / 100).toFixed(2)} (${row.rating_count})` : '—');

async function resultsView() {
    const { kpi } = await api(`${base}/me/kpi`);
    const figure = (label, value) => html`<div class="grid gap-1"><dt class="label">${label}</dt><dd class="text-lg font-semibold tabular-nums">${value}</dd></div>`;

    return html`${pageHead(t('My results'), { kicker: t('Last 30 days') })}${panel(t('My results, last 30 days'), html`
        <dl class="grid grid-cols-2 gap-6 sm:grid-cols-4">
            ${figure(t('Visits completed'), kpi.bookings_completed)}
            ${figure(t('Revenue'), cash(kpi.revenue_minor))}
            ${figure(t('My commission'), cash(kpi.commission_minor))}
            ${figure(t('Rating'), rating(kpi))}
            ${figure(t('Days present'), kpi.days_present)}
            ${figure(t('Shifts planned'), kpi.shifts)}
            ${figure(t('Late arrivals'), kpi.late_arrivals)}
            ${figure(t('Tasks done'), kpi.tasks_done)}
            ${figure(t('Tasks overdue'), kpi.tasks_overdue)}
        </dl>`)}`;
}

async function teamView() {
    const { team } = await api(`${base}/reports/team`);
    return html`${pageHead(t('Team'), { kicker: t('Last 30 days') })}${panel(t('Team, last 30 days'), team.length
        ? html`<div class="overflow-x-auto"><table class="rows">
                <thead><tr><th>${t("Employee")}</th><th>${t("Place")}</th><th class="num">${t("Visits")}</th><th class="num">${t("Revenue")}</th><th class="num">${t("Commission")}</th><th class="num">${t("Present / shifts")}</th><th class="num">${t("Late")}</th><th class="num">${t("Tasks done")}</th><th class="num">${t("Overdue")}</th><th class="num">${t("Rating")}</th></tr></thead>
                <tbody>${team.map((m) => html`<tr>
                    <td><span class="flex items-center gap-2.5 font-semibold"><span class="person">${initials(m.name)}</span>${m.name}</span></td><td>${branchName(m.branch_id)}</td>
                    <td class="num">${m.bookings_completed}</td><td class="num">${cash(m.revenue_minor)}</td><td class="num">${cash(m.commission_minor)}</td>
                    <td class="num">${m.days_present}/${m.shifts}</td><td class="num">${m.late_arrivals}</td>
                    <td class="num">${m.tasks_done}</td><td class="num">${m.tasks_overdue}</td><td class="num">${rating(m)}</td></tr>`)}</tbody>
            </table></div>`
        : empty(t('No employees yet.')))}`;
}

const CHANNEL_NAMES = { web: t('Website'), telegram_bot: t('Telegram bot'), telegram_mini_app: t('Telegram Mini App'), mobile_app: t('Mobile app'), external_api: t('External API'), physical_pos: t('At the desk') };
const METHOD_NAMES = { cash: t('Cash'), card_terminal: t('Card terminal'), bank_transfer: t('Bank transfer'), online: t('Online') };

async function moneyView() {
    const [{ channels }, { rows }, due] = await Promise.all([api(`${base}/reports/channels`), api(`${base}/reports/branch-payments`), api(`${base}/refunds-due`)]);
    const active = Object.entries(channels).filter(([, c]) => c.bookings > 0);
    const feesUnknown = rows.some((r) => r.fee_unknown > 0);
    // Desk payments carry no fees; the columns appear once there is a fee to show.
    const showFees = rows.some((r) => r.provider_fees_minor > 0 || r.platform_fees_minor > 0 || r.fee_unknown > 0);

    const totals = active.reduce((sum, [, c]) => ({ bookings: sum.bookings + c.bookings, cancelled: sum.cancelled + c.cancelled, paid: sum.paid + c.paid_bookings, revenue: sum.revenue + c.revenue_minor }), { bookings: 0, cancelled: 0, paid: 0, revenue: 0 });
    const net = rows.reduce((sum, r) => sum + r.net_minor, 0);
    const percent = (part, whole) => (whole ? `${Math.round((part / whole) * 100)}%` : '—');

    return html`
        ${pageHead(t('Money'), { kicker: t('Last 30 days') })}

        <div class="grid grid-cols-2 gap-3 lg:grid-cols-4">
            ${stat(t('Revenue'), cash(totals.revenue))}
            ${stat(t('Net received'), cash(net))}
            ${stat(t('Bookings'), totals.bookings)}
            ${stat(t('Cancelled'), percent(totals.cancelled, totals.bookings))}
        </div>

${due.rows.length > 0 && panel(t('Money to return'), html`
            <p class="text-muted">${t('These bookings were cancelled after the customer had paid. Cash and terminal payments are returned at the desk. Online payments are returned in the payment provider’s dashboard; they leave this list once the provider confirms.')}</p>
            <div class="overflow-x-auto"><table class="rows">
                <thead><tr><th>${t("Customer")}</th><th>${t("Booking")}</th><th>${t("Paid by")}</th><th class="num">${t("To return")}</th><th></th></tr></thead>
                <tbody>${due.rows.map((r) => html`<tr>
                    <td><span class="font-semibold">${r.booking.customer.name}</span><br><span class="text-muted">${r.booking.customer.phone ?? ''}</span></td>
                    <td>${r.booking.service}<br><span class="text-muted">${time.day(r.booking.starts_at)} ${time.time(r.booking.starts_at)} · ${branchName(r.branch_id)}</span></td>
                    <td>${METHOD_NAMES[r.method] ?? r.method}</td>
                    <td class="num font-semibold">${cash(r.refundable_minor)}</td>
                    <td class="text-right">${r.awaiting_provider_minor >= r.refundable_minor
                        ? html`<span class="badge badge-wait">${t("Waiting for the provider")}</span>`
                        : html`<button class="btn btn-small btn-primary" data-action="refund" data-ref="${r.payment_reference}" data-amount="${r.refundable_minor - r.awaiting_provider_minor}" data-online="${String(r.method === 'online')}">${t('Return :amount', { amount: cash(r.refundable_minor - r.awaiting_provider_minor) })}</button>`}</td>
                </tr>`)}</tbody>
            </table></div>`)}

        ${panel(t('Where bookings come from, last 30 days'), active.length
            ? html`<div class="grid gap-3">
                    <div class="share-bar" role="img" aria-label="${active.map(([name, c]) => `${CHANNEL_NAMES[name] ?? name} ${percent(c.bookings, totals.bookings)}`).join(', ')}">
                        ${active.map(([, c], i) => html`<span class="series-${i + 1}" style="flex: ${c.bookings}"></span>`)}
                    </div>
                    <ul class="flex flex-wrap gap-x-5 gap-y-1 text-sm">${active.map(([name, c], i) => html`
                        <li class="flex items-center gap-2"><span class="swatch series-${i + 1}"></span>${CHANNEL_NAMES[name] ?? name}<span class="font-semibold tabular-nums">${percent(c.bookings, totals.bookings)}</span></li>`)}</ul>
                </div>
                <div class="overflow-x-auto"><table class="rows">
                    <thead><tr><th>${t("Channel")}</th><th class="num">${t("Bookings")}</th><th class="num">${t("Cancelled")}</th><th class="num">${t("Paid")}</th><th class="num">${t("Paid share")}</th><th class="num">${t("Revenue")}</th></tr></thead>
                    <tbody>${active.map(([name, c]) => html`<tr>
                        <td class="font-semibold"><span class="flex items-center gap-2"><span class="swatch series-${active.findIndex(([n]) => n === name) + 1}"></span>${CHANNEL_NAMES[name] ?? name}</span></td><td class="num">${c.bookings}</td><td class="num">${c.cancelled}</td>
                        <td class="num">${c.paid_bookings}</td><td class="num">${(c.conversion_bps / 100).toFixed(1)}%</td><td class="num">${cash(c.revenue_minor)}</td></tr>`)}</tbody>
                </table></div>`
            : empty(t('No bookings in the last 30 days.')))}

        ${panel(t('Payments by place, last 30 days'), rows.length
            ? html`<div class="overflow-x-auto"><table class="rows">
                    <thead><tr><th>${t("Place")}</th><th>${t("Paid by")}</th><th class="num">${t("Payments")}</th><th class="num">${t("Gross")}</th>${showFees && html`<th class="num">${t("Provider fees")}</th><th class="num">${t("Platform fees")}</th>`}<th class="num">${t("Refunded")}</th><th class="num">${t("Net")}</th></tr></thead>
                    <tbody>${rows.map((r) => html`<tr>
                        <td class="font-semibold">${branchName(r.branch_id)}</td><td>${METHOD_NAMES[r.method] ?? r.method}</td><td class="num">${r.payments}</td>
                        <td class="num">${cash(r.gross_minor)}</td>${showFees && html`<td class="num">${cash(r.provider_fees_minor)}${r.fee_unknown > 0 ? '*' : ''}</td>
                        <td class="num">${cash(r.platform_fees_minor)}</td>`}<td class="num">${cash(r.refunded_minor)}</td><td class="num font-bold">${cash(r.net_minor)}</td></tr>`)}</tbody>
                </table></div>
                ${feesUnknown && html`<p class="text-muted">${t('* The provider has not reported its fee for some of these payments, so the fee and net shown are not final.')}</p>`}`
            : empty(t('No payments in the last 30 days.')))}`;
}

// ---- Shell ---------------------------------------------------------------

const admin = createAdmin({ base, org, state, panel, empty, toMinor, me: membershipId });
const VIEWS = { today: todayView, tasks: tasksView, results: resultsView, team: teamView, money: moneyView, admin: async () => html`${pageHead(t('Admin'))}${await admin.view()}` };

/** The sections in the rail (a bar along the bottom on a phone); drawn once, then only the chosen one changes. */
function renderTabs() {
    const tabs = $('tabs');
    if (!tabs.dataset.ready) {
        tabs.innerHTML = html`${TABS.map(([key, label]) => html`<button role="tab" class="rail-item" data-tab="${key}">${icon(TAB_ICONS[key])}${label}</button>`)}`;
        tabs.dataset.ready = '1';
    }
    tabs.querySelectorAll('[data-tab]').forEach((tab) => tab.setAttribute('aria-selected', String(tab.dataset.tab === state.tab)));
}

/** Fill a form's time list with the free times for its employee, service and day. */
async function fillSlots(form) {
    const select = form.starts_at;
    const employee = catalog.employees.find((e) => e.id === Number(form.employee.value));
    const branch = form.dataset.branch ?? employee?.branch_id ?? catalog.branches[0]?.id;
    select.innerHTML = html`<option value="">${t('Looking for free times…')}</option>`;
    select.disabled = true;
    try {
        const { slots } = await api(`public/${org.slug}/slots`, { query: { branch_id: branch, service_id: form.service.value, employee_id: form.employee.value, date: form.day.value } });
        select.innerHTML = slots.length
            ? html`${slots.map((iso) => html`<option value="${iso}">${time.time(iso)}</option>`)}`
            : html`<option value="">${t('No free times on this day. Try another day.')}</option>`;
        select.disabled = slots.length === 0;
    } catch (error) {
        select.innerHTML = html`<option value="">${error.message}</option>`;
    }
}

/** What was on screen last time: a new section, day or layout settles in; a refresh after an action does not. */
let shownKey = '';

async function show() {
    renderTabs();
    const tab = state.tab;
    try {
        const markup = await VIEWS[tab]();
        if (tab === state.tab) {
            const key = `${tab}|${state.date}|${state.layout}`;
            const entering = key !== shownKey;
            shownKey = key;
            view.classList.remove('view-enter');
            view.innerHTML = markup;
            if (entering) {
                void view.offsetWidth;
                view.classList.add('view-enter');
                countUp(view.querySelectorAll('.stat-value'));
            }
            view.querySelectorAll('form[data-slots]').forEach(fillSlots);
            if (state.focus) {
                document.getElementById(`visit-${state.focus}`)?.scrollIntoView({ block: 'center', behavior: 'smooth' });
                state.focus = null;
            }
        }
    } catch (error) {
        view.innerHTML = html`<p class="notice notice-bad" role="alert">${error.message}</p>`;
    }
}

/** Runs one action, reports the outcome in the page notice, and reloads the current tab. */
async function run(control, action, done) {
    control.disabled = true;
    try {
        const result = await action();
        if (done) flash(typeof done === 'function' ? done(result) : done);
        if (state.tab === 'admin') catalog = await api(`public/${org.slug}/catalog`).catch(() => catalog);
        await show();
    } catch (error) {
        flash(error.message, 'bad');
        control.disabled = false;
    }
}

const ACTIONS = {
    'check-in': (b) => run(b, () => api(`${base}/attendance/check-in`, { method: 'POST' }),
        ({ attendance }) => (attendance.late_minutes
            ? t('Checked in at :time, :minutes min after the shift started.', { time: time.time(attendance.checked_in_at), minutes: attendance.late_minutes })
            : t('Checked in at :time.', { time: time.time(attendance.checked_in_at) }))),
    'check-out': (b) => run(b, () => api(`${base}/attendance/check-out`, { method: 'POST' }), ({ attendance }) => t('Checked out at :time.', { time: time.time(attendance.checked_out_at) })),
    decide: (b) => run(b, () => api(`${base}/bookings/${b.dataset.ref}/decision`, { method: 'POST', body: { decision: b.dataset.decision } }),
        b.dataset.decision === 'approve' ? t('Booking approved.') : t('Booking rejected.')),
    complete: (b) => run(b, () => api(`${base}/bookings/${b.dataset.ref}/complete`, { method: 'POST' }), t('Visit marked as completed.')),
    refund: (b) => run(b, () => api(`${base}/payments/${b.dataset.ref}/refunds`, { method: 'POST', body: { amount_minor: Number(b.dataset.amount), reason: t('Booking cancelled') } }),
        b.dataset.online === 'true' ? t('Refund recorded. Now return the money in the payment provider\u2019s dashboard.') : t('Refund recorded. Hand the money back to the customer.')),
    'new-booking': () => { state.newBooking = !state.newBooking; show(); },
    'day-shift': (b) => { state.date = shiftDay(state.date, Number(b.dataset.days)); show(); },
    'day-today': () => { state.date = time.dateKey(); show(); },
    layout: (b) => { state.layout = b.dataset.layout; show(); },
    'visit-focus': (b) => { state.layout = 'list'; state.focus = b.dataset.ref; show(); },
    'move-open': (b) => { state.moveFor = b.dataset.ref; state.cancelFor = null; show(); },
    'move-close': () => { state.moveFor = null; show(); },
    'cancel-ask': (b) => { state.cancelFor = b.dataset.ref; state.moveFor = null; show(); },
    'cancel-no': () => { state.cancelFor = null; show(); },
    'cancel-yes': (b) => run(b, async () => {
        await api(`${base}/bookings/${b.dataset.ref}/cancel`, { method: 'POST' });
        state.cancelFor = null;
    }, t('Booking cancelled.')),
    'pay-open': (b) => { state.payFor = b.dataset.ref; show(); },
    'pay-close': () => { state.payFor = null; show(); },
    task: (b) => run(b, () => api(`${base}/tasks/${b.dataset.id}/status`, { method: 'POST', body: { status: b.dataset.status } }), t('Task updated.')),
    'report-open': (b) => { state.reportFor = Number(b.dataset.id); show(); },
    'report-close': () => { state.reportFor = null; show(); },
    'telegram-link': (b) => run(b, async () => { state.telegram = await api(`${base}/telegram/link-tokens`, { method: 'POST' }); }),
    'telegram-unlink': (b) => run(b, async () => { state.telegram = null; return api(`${base}/telegram/link`, { method: 'DELETE' }); },
        ({ revoked }) => (revoked ? t('Telegram disconnected.') : t('Telegram was not connected.'))),
};

const FORMS = {
    'new-booking': (form, button) => run(button, async () => {
        if (!form.starts_at.value) throw new Error(t('Choose a time.'));
        const employee = catalog.employees.find((e) => e.id === Number(form.employee.value));
        await api(`${base}/bookings`, { method: 'POST', body: {
            branch_id: employee?.branch_id ?? catalog.branches[0]?.id,
            service_id: Number(form.service.value),
            employee_id: Number(form.employee.value),
            starts_at: form.starts_at.value,
            name: form.name.value.trim(),
            phone: form.phone.value.replace(/[\s()-]/g, ''),
        } });
        state.newBooking = false;
        state.date = time.dateKey(new Date(form.starts_at.value));
    }, t('Booking saved.')),
    move: (form, button) => run(button, async () => {
        if (!form.starts_at.value) throw new Error(t('Choose a time.'));
        await api(`${base}/bookings/${form.dataset.ref}/reschedule`, { method: 'POST', body: { starts_at: form.starts_at.value } });
        state.moveFor = null;
        state.date = time.dateKey(new Date(form.starts_at.value));
    }, t('Booking moved.')),
    pay: (form, button) => run(button, async () => {
        await api(`${base}/bookings/${form.dataset.ref}/offline-payments`, { method: 'POST', body: { amount_minor: toMinor(form.amount.value), method: form.method.value } });
        state.payFor = null;
    }, t('Payment recorded.')),
    shift: (form, button) => run(button, () => {
        const employee = catalog.employees.find((e) => e.id === Number(form.employee.value));
        return api(`${base}/shifts`, { method: 'POST', body: {
            membership_id: employee.id,
            branch_id: employee.branch_id ?? catalog.branches[0]?.id,
            starts_at: time.toIso(`${form.day.value}T${form.from.value}`),
            ends_at: time.toIso(`${form.day.value}T${form.to.value}`),
        } });
    }, t('Shift planned.')),
    assign: (form, button) => run(button, () => api(`${base}/tasks`, { method: 'POST', body: {
        assignee_membership_id: Number(form.employee.value),
        title: form.title.value.trim(),
        description: form.description.value.trim() || null,
        due_at: time.toIso(form.due.value),
    } }), t('Task given.')),
    report: (form, button) => run(button, async () => {
        await api(`${base}/tasks/${form.dataset.id}/reports`, { method: 'POST', body: { text: form.text.value.trim() } });
        state.reportFor = null;
    }, t('Report sent.')),
};

$('tabs').addEventListener('click', (event) => {
    const tab = event.target.closest('[data-tab]');
    if (!tab) return;
    state.tab = tab.dataset.tab;
    state.adminSecret = null;
    $('notice').hidden = true;
    show();
});

view.addEventListener('click', (event) => {
    const button = event.target.closest('[data-action]');
    if (!button) return;
    const adminAction = admin.actions[button.dataset.action];
    if (adminAction) run(button, () => adminAction(button), adminAction.done);
    else ACTIONS[button.dataset.action](button);
});

view.addEventListener('submit', (event) => {
    event.preventDefault();
    const form = event.target;
    const button = form.querySelector('button.btn-primary');
    const adminForm = admin.forms[form.dataset.form];
    if (adminForm) run(button, async () => adminForm.action(form), adminForm.done);
    else FORMS[form.dataset.form](form, button);
});

view.addEventListener('change', (event) => {
    const slotForm = event.target.closest('form[data-slots]');
    if (slotForm && ['employee', 'service', 'day'].includes(event.target.name)) fillSlots(slotForm);
    if (event.target.dataset.notify) admin.toggleNotification(event.target, flash);
    if (event.target.id === 'visit-date' && event.target.value) {
        state.date = event.target.value;
        show();
    }
});

// Staff should know why bookings have stopped coming in, or are about to.
if (workspace.subscription.status === 'suspended') {
    flash(t('The subscription for this business is not paid, so customers cannot make new bookings.'), 'bad');
} else if (workspace.subscription.status === 'grace') {
    flash(t('The paid period for this business has ended. Bookings stop soon unless it is paid.'), 'bad');
}

/** The top bar's clock and date, in the business's time zone. */
function tickClock() {
    const now = new Date().toISOString();
    $('clock').textContent = time.time(now);
    $('clock-day').textContent = time.longDay(now);
}
tickClock();
setInterval(tickClock, 15_000);

// Branch and employee names come from the same public catalog the booking page uses.
api(`public/${org.slug}/catalog`)
    .then((data) => { catalog = data; })
    .catch(() => {})
    .finally(show);
