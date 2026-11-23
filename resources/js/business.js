/*
 * Public business page: pick a service, place, specialist, day and time,
 * then book. All data and every rule come from /api/v1/public.
 */
import { act, api, clock, html, money, t } from './lib.js';

const root = document.getElementById('business');
const org = root.dataset.org;
const $ = (id) => document.getElementById(id);

const state = { catalog: null, serviceId: null, branchId: null, employeeId: null, date: null, slot: null, slots: null, slotsError: null };
let time;

const service = () => state.catalog.services.find((s) => s.id === state.serviceId);
const branch = () => state.catalog.branches.find((b) => b.id === state.branchId);
const employee = () => state.catalog.employees.find((e) => e.id === state.employeeId);
const employeesHere = () => state.catalog.employees.filter((e) => e.branch_id === state.branchId);

function render() {
    const { catalog } = state;
    const currency = catalog.organization.currency;

    $('services').innerHTML = catalog.services.length
        ? html`${catalog.services.map((s) => html`
            <button type="button" class="choice" data-pick="serviceId" data-id="${s.id}" aria-pressed="${String(s.id === state.serviceId)}">
                <span class="font-semibold">${s.name}</span>
                <span class="text-muted">${s.duration_minutes} ${t('min')} · ${money(s.price_minor, currency)}</span>
            </button>`)}`
        : html`<p class="text-muted">${t("This business has not published any services yet.")}</p>`;

    $('step-who').hidden = !state.serviceId;
    $('branches').hidden = catalog.branches.length < 2;
    $('branches').innerHTML = html`${catalog.branches.map((b) => html`
        <button type="button" class="choice" data-pick="branchId" data-id="${b.id}" aria-pressed="${String(b.id === state.branchId)}">
            <span class="font-semibold">${b.name}</span>
            <span class="text-muted">${b.address ?? ''} ${b.opens_at}–${b.closes_at}</span>
        </button>`)}`;
    $('employees').innerHTML = !state.branchId
        ? ''
        : employeesHere().length
            ? html`${employeesHere().map((e) => html`
                <button type="button" class="choice" data-pick="employeeId" data-id="${e.id}" aria-pressed="${String(e.id === state.employeeId)}">
                    <span class="font-semibold">${e.name}</span>
                </button>`)}`
            : html`<p class="col-span-full text-muted">${t("Nobody takes bookings at this place yet. Choose another one.")}</p>`;

    $('step-when').hidden = !state.employeeId;
    $('days').innerHTML = html`${time.upcomingDays(7).map((d) => html`
        <button type="button" class="choice min-w-18 justify-items-center" data-pick="date" data-id="${d.key}" aria-pressed="${String(d.key === state.date)}">
            <span class="label">${d.weekday}</span>
            <span class="tabular-nums text-xl font-bold">${d.dayOfMonth}</span>
            <span class="label">${d.month}</span>
        </button>`)}`;
    $('slots').innerHTML = !state.date
        ? html`<p class="col-span-full text-muted">${t("Choose a day to see free times.")}</p>`
        : state.slotsError
            ? html`<p class="notice notice-bad col-span-full">${state.slotsError}</p>`
            : state.slots === null
                ? html`<p class="col-span-full text-muted">${t("Looking for free times…")}</p>`
                : state.slots.length
                    ? html`${state.slots.map((iso) => html`
                        <button type="button" class="slot" data-pick="slot" data-id="${iso}" aria-pressed="${String(iso === state.slot)}">${time.time(iso)}</button>`)}`
                    : html`<p class="col-span-full text-muted">${t("No free times on this day. Try another day.")}</p>`;

    $('step-you').hidden = !state.slot;
    renderTicket(currency);
}

function renderTicket(currency) {
    const chosen = service();
    $('summary-main').innerHTML = html`
        <span class="label">${chosen ? `${chosen.name} · ${chosen.duration_minutes} ${t('min')}` : t('Your booking')}</span>
        <span class="summary-time ${state.slot ? '' : 'text-line'}">${state.slot ? time.time(state.slot) : '--:--'}</span>
        <span class="text-muted">${state.slot ? time.longDay(state.slot) : chosen ? t('Choose a specialist, day and time.') : t('Choose a service to start.')}</span>
        ${state.employeeId && html`
            <dl class="grid grid-cols-2 gap-3 text-sm">
                <div><dt class="label">${t("With")}</dt><dd class="font-semibold">${employee().name}</dd></div>
                <div><dt class="label">${t("At")}</dt><dd class="font-semibold">${branch().name}</dd></div>
            </dl>`}`;
    $('ticket-price').innerHTML = chosen
        ? html`<span class="label">${chosen.deposit_minor ? t('Deposit :amount', { amount: money(chosen.deposit_minor, currency) }) : t('To pay')}</span>
               <span class="tabular-nums text-lg font-bold">${money(chosen.price_minor, currency)}</span>`
        : '';
    $('book').disabled = !state.slot;
    $('book-hint').textContent = !state.slot
        ? ''
        : chosen.deposit_minor
            ? t('You pay on the next step. The visit is confirmed once the deposit arrives.')
            : state.catalog.online_payments ? t('You can pay online on the next step or at the visit.') : t('You pay at the visit.');
}

async function loadSlots() {
    state.slots = null;
    state.slotsError = null;
    state.slot = null;
    render();
    const asked = `${state.employeeId}|${state.date}`;
    try {
        const { slots } = await api(`public/${org}/slots`, {
            query: { branch_id: state.branchId, service_id: state.serviceId, employee_id: state.employeeId, date: state.date },
        });
        if (asked !== `${state.employeeId}|${state.date}`) return; // the person has already chosen something else
        state.slots = slots;
    } catch (error) {
        state.slotsError = error.message;
    }
    render();
}

/** Choosing something earlier in the flow clears what depended on it. */
function pick(field, value) {
    state[field] = value;
    if (field === 'serviceId') {
        if (state.catalog.branches.length === 1) state.branchId = state.catalog.branches[0].id;
        if (state.employeeId && state.date) return loadSlots();
    }
    if (field === 'branchId') {
        state.employeeId = null;
        state.slot = null;
        state.slots = null;
    }
    if ((field === 'employeeId' || field === 'date') && state.employeeId && state.date) return loadSlots();
    return render();
}

root.addEventListener('click', (event) => {
    const button = event.target.closest('[data-pick]');
    if (!button) return;
    const { pick: field, id } = button.dataset;
    pick(field, field === 'date' || field === 'slot' ? id : Number(id));
});

$('book').addEventListener('click', () => {
    const form = $('details');
    const notice = $('book-error');
    if (!form.reportValidity()) return;

    act($('book'), async () => {
        const { booking } = await api(`public/${org}/bookings`, {
            method: 'POST',
            body: {
                branch_id: state.branchId,
                service_id: state.serviceId,
                employee_id: state.employeeId,
                starts_at: state.slot,
                name: form.name.value.trim(),
                phone: form.phone.value.replace(/[\s()-]/g, ''),
                email: form.email.value.trim() || null,
            },
        });
        window.location.assign(`/booking/${booking.reference}`);
    }, notice).then(() => {
        // Someone else took the time while this person was typing: show what is free now.
        if (!notice.hidden && state.date) loadSlots();
    });
});

api(`public/${org}/catalog`)
    .then((catalog) => {
        state.catalog = catalog;
        if (!catalog.accepting_bookings) {
            $('load-error').textContent = t('This business is not taking new bookings right now.');
            $('load-error').hidden = false;
            document.querySelector('#business ol').hidden = true;
            document.querySelector('#business aside').hidden = true;
        }
        time = clock(catalog.organization.timezone);
        $('places').innerHTML = html`${catalog.branches.map((b) => html`<li>${b.name}${b.address ? `, ${b.address}` : ''} · ${b.opens_at}–${b.closes_at}</li>`)}`;
        render();
    })
    .catch((error) => {
        $('load-error').textContent = error.message;
        $('load-error').hidden = false;
    });
