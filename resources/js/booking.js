/*
 * The customer's page for one booking: status, payment, cancellation, rating.
 *
 * Coming back from the payment provider proves nothing, so this page never
 * tells the server "paid". It only re-reads the booking until the server,
 * which hears from the provider directly, says so.
 */
import { act, api, clock, html, icon, money, stamp, t } from './lib.js';

const root = document.getElementById('booking');
const reference = root.dataset.reference;
const $ = (id) => document.getElementById(id);
const returnedFromCheckout = new URLSearchParams(window.location.search).has('checkout');

let booking;
let confirmingCancel = false;
let rating = 0;
/** The customer is choosing a new time: { day, slots, slot } or null. */
let moving = null;

function headline() {
    if (booking.status === 'cancelled') return t('This booking is cancelled.');
    if (booking.status === 'completed') return t('Thank you for your visit.');
    if (booking.awaiting_approval) return t('Waiting for the business to approve your booking.');
    if (booking.status === 'confirmed' && !booking.online_payments && booking.outstanding_minor > 0) return t('See you there. You pay at the visit.');
    if (booking.status === 'pending' && booking.pay_by) {
        return t('Pay the deposit by :time to keep this time. After that it is offered to other customers.', { time: clock(booking.organization.timezone).time(booking.pay_by) });
    }
    if (booking.status === 'pending') return t('Pay the deposit to confirm your booking.');
    return t('See you there.');
}

/** The outcome in a few words, with a mark and its colour. */
function outcome() {
    if (booking.status === 'cancelled') return { title: t('Booking cancelled'), glyph: 'calendar', tone: 'var(--color-rose)' };
    if (booking.status === 'completed') return { title: t('Visit completed'), glyph: 'heart', tone: 'var(--color-brand)' };
    if (booking.status === 'pending') return { title: booking.awaiting_approval ? t('Waiting for approval') : t('Waiting for payment'), glyph: 'clock', tone: 'var(--color-amber)' };
    return { title: t('Booking confirmed'), glyph: 'check', tone: 'var(--color-brand)' };
}

/** An .ics file for the customer's own calendar, made here from the booking. */
function calendarFile() {
    const stampOf = (iso) => new Date(iso).toISOString().replace(/[-:]/g, '').replace(/\.\d{3}/, '');
    const text = (value) => String(value ?? '').replace(/[\\;,]/g, (c) => `\\${c}`).replace(/\n/g, ' ');
    const lines = [
        'BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//Broner//Booking//EN', 'BEGIN:VEVENT',
        `UID:${reference}@broner`, `DTSTAMP:${stampOf(new Date().toISOString())}`,
        `DTSTART:${stampOf(booking.starts_at)}`, `DTEND:${stampOf(booking.ends_at)}`,
        `SUMMARY:${text(`${booking.service} · ${booking.organization.name}`)}`,
        `LOCATION:${text([booking.branch.name, booking.branch.address].filter(Boolean).join(', '))}`,
        `URL:${window.location.origin}/booking/${reference}`,
        'END:VEVENT', 'END:VCALENDAR',
    ];
    return `data:text/calendar;charset=utf-8,${encodeURIComponent(lines.join('\r\n'))}`;
}

function render() {
    const time = clock(booking.organization.timezone);
    const mark = outcome();
    const hero = $('status-hero');
    const said = `${mark.title}|${headline()}`;
    // The mark plays once per outcome, not on every redraw while the page waits for a payment.
    if (hero.dataset.said !== said) {
        hero.dataset.said = said;
        hero.classList.remove('status-enter');
        hero.innerHTML = html`
            <span class="status-mark" style="--tone: ${mark.tone}">${icon(mark.glyph)}</span>
            <h1 class="text-3xl font-semibold tracking-tight">${mark.title}</h1>
            <p class="measure text-muted">${headline()}</p>`;
        void hero.offsetWidth;
        hero.classList.add('status-enter');
    }
    const open = booking.status === 'pending' || booking.status === 'confirmed';
    const upcoming = new Date(booking.starts_at) > new Date();
    const depositDue = booking.paid_minor === 0 && booking.deposit_minor > 0 && booking.deposit_minor < booking.outstanding_minor;

    $('summary-main').innerHTML = html`
        <div class="flex items-start justify-between gap-3">
            <span class="label">${booking.service}</span>
            ${stamp(booking.status)}
        </div>
        <span class="summary-time ${booking.status === 'cancelled' ? 'line-through opacity-50' : ''}">${time.time(booking.starts_at)}</span>
        <span class="text-muted">${time.longDay(booking.starts_at)}, ${t('until :time', { time: time.time(booking.ends_at) })}</span>
        <dl class="grid grid-cols-2 gap-3 text-sm">
            <div><dt class="label">${t("With")}</dt><dd class="font-semibold">${booking.employee ?? t('Any specialist')}</dd></div>
            <div><dt class="label">${t("At")}</dt><dd class="font-semibold">${booking.branch.name}</dd><dd class="text-muted">${booking.branch.address ?? ''}</dd></div>
        </dl>
        `;

    $('summary-foot').innerHTML = html`
        <dl class="grid gap-1 text-sm">
            <div class="flex justify-between gap-4"><dt class="text-muted">${t("Price")}</dt><dd class="tabular-nums">${money(booking.total_minor, booking.currency)}</dd></div>
            <div class="flex justify-between gap-4"><dt class="text-muted">${t("Paid")}</dt><dd class="tabular-nums">${money(booking.paid_minor - booking.refunded_minor, booking.currency)}</dd></div>
            ${booking.refunded_minor > 0 && html`
                <div class="flex justify-between gap-4"><dt class="text-muted">${t("Refunded")}</dt><dd class="tabular-nums">${money(booking.refunded_minor, booking.currency)}</dd></div>`}
            <div class="flex items-center justify-between gap-4 pt-1"><dt>${stamp(booking.payment_status)}</dt>
                <dd class="tabular-nums text-lg font-bold">${open ? html`${money(booking.outstanding_minor, booking.currency)} <span class="label">${t('to pay')}</span>` : ''}</dd></div>
        </dl>
        <div id="action-error" class="notice notice-bad" role="alert" hidden></div>
        ${open && upcoming && !moving && !confirmingCancel && html`
            <a class="btn btn-primary" href="${calendarFile()}" download="broner-${reference.slice(0, 8)}.ics">${icon('calendar')}${t('Add to calendar')}</a>`}
        ${open && booking.online_payments && booking.outstanding_minor > 0 && html`
            <div class="grid gap-2">
                ${depositDue && html`<button class="btn btn-primary" data-pay="deposit">${t('Pay deposit :amount', { amount: money(booking.deposit_minor, booking.currency) })}</button>`}
                <button class="btn ${depositDue ? '' : 'btn-primary'}" data-pay="full">${t('Pay :amount', { amount: money(booking.outstanding_minor, booking.currency) })}</button>
            </div>`}
        ${open && upcoming && !confirmingCancel && (moving
            ? html`<div class="grid gap-3">
                    <span class="label">${t('Choose a new time')}</span>
                    <div class="flex gap-2 overflow-x-auto pb-1">${time.upcomingDays(7).map((d) => html`
                        <button type="button" class="choice min-w-16 justify-items-center" data-move-day="${d.key}" aria-pressed="${String(d.key === moving.day)}">
                            <span class="label">${d.weekday}</span><span class="text-lg font-bold">${d.dayOfMonth}</span></button>`)}</div>
                    ${moving.day && (moving.slots === null
                        ? html`<p class="text-muted">${t('Looking for free times…')}</p>`
                        : moving.slots.length
                            ? html`<div class="grid grid-cols-3 gap-2">${moving.slots.map((iso) => html`
                                <button type="button" class="slot" data-move-slot="${iso}" aria-pressed="${String(iso === moving.slot)}">${time.time(iso)}</button>`)}</div>`
                            : html`<p class="text-muted">${t('No free times on this day. Try another day.')}</p>`)}
                    <div class="grid grid-cols-2 gap-2">
                        <button class="btn btn-primary" data-move="save" ${moving.slot ? '' : 'disabled'}>${t('Move booking')}</button>
                        <button class="btn" data-move="close">${t('Keep current time')}</button>
                    </div>
                </div>`
            : html`<button class="btn" data-move="open">${t('Change time')}</button>`)}
        ${open && upcoming && !moving && (confirmingCancel
            ? html`<div class="grid gap-2">
                    <p class="text-sm">${t("Cancel this booking? The time will be offered to other customers.")}</p>
                    <div class="grid grid-cols-2 gap-2">
                        <button class="btn btn-danger" data-cancel="yes">${t("Cancel booking")}</button>
                        <button class="btn" data-cancel="no">${t("Keep booking")}</button>
                    </div>
                </div>`
            : html`<button class="btn btn-danger" data-cancel="ask">${t("Cancel booking")}</button>`)}
        ${booking.status === 'completed' && (booking.feedback_left
            ? html`<p class="notice notice-good">${t("Your rating is saved. Thank you.")}</p>`
            : html`<form id="feedback" class="grid gap-3">
                    <fieldset class="grid gap-2">
                        <legend class="label">${t("Rate your visit")}</legend>
                        <div class="grid grid-cols-5 gap-2">
                            ${[1, 2, 3, 4, 5].map((n) => html`<button type="button" class="slot" data-rate="${n}" aria-pressed="${String(n === rating)}" aria-label="${t(':n out of 5', { n })}">${n}</button>`)}
                        </div>
                    </fieldset>
                    <label class="field">${t('Comment (optional)')}<textarea name="comment" rows="2" maxlength="2000"></textarea></label>
                    <button class="btn btn-primary" ${rating ? '' : 'disabled'}>${t("Send rating")}</button>
                </form>`)}`;
}

async function load() {
    booking = (await api(`public/bookings/${reference}`)).booking;
    render();
}

function showError(error) {
    $('error').textContent = error.message;
    $('error').hidden = false;
}

/** After checkout, wait for the server to hear from the provider. Gives up politely after two minutes. */
async function waitForPayment() {
    const paidBefore = booking.paid_minor;
    const wait = $('payment-wait');
    wait.hidden = false;
    wait.textContent = t('Waiting for the payment provider to confirm your payment…');

    for (let attempt = 0; attempt < 40; attempt++) {
        await new Promise((resolve) => setTimeout(resolve, 3000));
        await load().catch(() => {});
        if (booking.paid_minor > paidBefore) {
            wait.className = 'notice notice-good';
            wait.textContent = t('Payment received.');
            return;
        }
    }
    wait.textContent = t('The payment is not confirmed yet. If you paid, this page will show it once the provider confirms; nothing more is needed from you.');
}

root.addEventListener('click', (event) => {
    const button = event.target.closest('button');
    if (!button) return;
    const notice = $('action-error');

    if (button.dataset.pay) {
        act(button, async () => {
            const { payment } = await api(`public/bookings/${reference}/payments`, {
                method: 'POST',
                body: { purpose: button.dataset.pay, return_url: `${window.location.origin}/booking/${reference}?checkout=1` },
            });
            if (!payment.payment_url) throw new Error(t('Online payment is not available for this booking right now. You can pay at the visit.'));
            window.location.assign(payment.payment_url);
        }, notice);
    } else if (button.dataset.move === 'open' || button.dataset.move === 'close') {
        moving = button.dataset.move === 'open' ? { day: null, slots: null, slot: null } : null;
        render();
    } else if (button.dataset.moveDay) {
        moving = { day: button.dataset.moveDay, slots: null, slot: null };
        render();
        const asked = moving.day;
        api(`public/${booking.organization.slug}/slots`, { query: { ...booking.slot_query, date: asked } })
            .then(({ slots }) => { if (moving?.day === asked) { moving.slots = slots; render(); } })
            .catch((error) => { if (moving?.day === asked) { moving.slots = []; render(); showError(error); } });
    } else if (button.dataset.moveSlot) {
        moving.slot = button.dataset.moveSlot;
        render();
    } else if (button.dataset.move === 'save') {
        act(button, async () => {
            booking = (await api(`public/bookings/${reference}/reschedule`, { method: 'POST', body: { starts_at: moving.slot } })).booking;
            moving = null;
            render();
        }, notice);
    } else if (button.dataset.cancel === 'ask' || button.dataset.cancel === 'no') {
        confirmingCancel = button.dataset.cancel === 'ask';
        render();
    } else if (button.dataset.cancel === 'yes') {
        act(button, async () => {
            booking = (await api(`public/bookings/${reference}/cancel`, { method: 'POST' })).booking;
            confirmingCancel = false;
            render();
        }, notice);
    } else if (button.dataset.rate) {
        const comment = document.querySelector('#feedback textarea').value;
        rating = Number(button.dataset.rate);
        render();
        document.querySelector('#feedback textarea').value = comment;
    }
});

root.addEventListener('submit', (event) => {
    event.preventDefault();
    const form = event.target;
    act(form.querySelector('button.btn-primary'), async () => {
        await api(`public/bookings/${reference}/feedback`, { method: 'POST', body: { rating, comment: form.comment.value.trim() || null } });
        await load();
    }, $('action-error'));
});

load()
    .then(() => returnedFromCheckout && booking.outstanding_minor > 0 && booking.status !== 'cancelled' && waitForPayment())
    .catch(showError);
