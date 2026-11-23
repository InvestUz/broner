/*
 * Super Admin: businesses on the platform and the Telegram bots that serve
 * them. Reads and writes /api/v1/platform, which answers "not found" to
 * anyone who is not a platform operator.
 */
import { api, html, money, shortDate, subscriptionBadge, t } from './lib.js';

const $ = (id) => document.getElementById(id);
const view = $('view');
let data;
/** A temporary password just issued; shown until the next action. */
let issued = null;
/** A replacement password for an owner; shown until the next action. */
let reset = null;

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

const panel = (title, body) => html`<section class="panel grid gap-4"><h2>${title}</h2>${body}</section>`;
const option = (value, label) => html`<option value="${value}">${label}</option>`;

function render() {
    view.innerHTML = html`
        ${reset && html`
            <div class="notice notice-good grid gap-1" role="status">
                <span>${t(':email can now sign in with this temporary password. It is shown only now.', { email: reset.email })}</span>
                <code class="tabular-nums text-lg font-bold select-all">${reset.password}</code>
            </div>`}
        ${issued && html`
            <div class="notice notice-good grid gap-1" role="status">
                <span>${t(':name is open. The owner signs in with :email and this temporary password. It is shown only now.', { name: issued.name, email: issued.email })}</span>
                <code class="tabular-nums text-lg font-bold select-all">${issued.password}</code>
            </div>`}

        ${panel(t('Businesses'), html`
            ${data.organizations.length
                ? html`<div class="grid gap-3">${data.organizations.map((o) => html`
                        <details class="border-t border-line pt-3 first:border-0 first:pt-0">
                            <summary class="flex cursor-pointer flex-wrap items-center justify-between gap-3">
                                <span class="grid">
                                    <span class="font-semibold">${o.name}</span>
                                    <span class="text-muted">/b/${o.slug} · ${t(':places places, :staff staff, :bookings bookings', { places: o.branches, staff: o.staff, bookings: o.bookings })}</span>
                                </span>
                                <span class="flex flex-wrap items-center gap-2 text-sm">
                                    ${o.subscription.plan === 'paid' && html`<span class="tabular-nums text-muted">${t(':amount a month', { amount: money(o.subscription.monthly_price_minor, o.currency) })}${o.subscription.paid_until ? ` · ${t('paid until :date', { date: shortDate(o.subscription.paid_until) })}` : ''}</span>`}
                                    ${subscriptionBadge(o.subscription)}
                                </span>
                            </summary>
                            <div class="grid gap-6 pt-4 lg:grid-cols-2">
                                <form class="grid content-start gap-3" data-form="plan" data-id="${o.id}">
                                    <label class="field">${t('Plan')}
                                        <select name="plan">
                                            <option value="free" ${o.subscription.plan === 'free' ? 'selected' : ''}>${t('Free: uses Broner at no charge')}</option>
                                            <option value="paid" ${o.subscription.plan === 'paid' ? 'selected' : ''}>${t('Paid: a monthly price')}</option>
                                        </select></label>
                                    <label class="field">${t('Monthly price, :currency', { currency: o.currency })}
                                        <input name="price" inputmode="decimal" value="${o.subscription.monthly_price_minor / 100}"></label>
                                    <p class="text-muted">${t('A paid business that has not paid stops taking new bookings :days days after its paid period ends. Nothing is deleted.', { days: o.subscription.grace_days })}</p>
                                    <button class="btn w-fit">${t('Save plan')}</button>
                                </form>
                                ${o.subscription.plan === 'paid' ? html`
                                    <form class="grid content-start gap-3 sm:grid-cols-2" data-form="payment" data-id="${o.id}">
                                        <label class="field">${t('Amount received, :currency', { currency: o.currency })}
                                            <input name="amount" inputmode="decimal" value="${o.subscription.monthly_price_minor / 100}" required></label>
                                        <label class="field">${t('Months paid for')}
                                            <input type="number" name="months" min="1" max="36" value="1" required></label>
                                        <label class="field">${t('How it was paid')}
                                            <select name="method"><option value="bank_transfer">${t('Bank transfer')}</option><option value="cash">${t('Cash')}</option><option value="card">${t('Card')}</option><option value="other">${t('Other')}</option></select></label>
                                        <label class="field">${t('Note (optional)')}<input name="note" maxlength="255"></label>
                                        <p class="text-muted sm:col-span-2">${t('Received so far: :amount', { amount: money(o.subscription_paid_minor, o.currency) })}</p>
                                        <button class="btn btn-primary w-fit sm:col-span-2">${t('Record payment')}</button>
                                    </form>`
                                    : html`<p class="text-muted">${t('This business uses Broner for free. Switch it to the paid plan to start charging.')}</p>`}
                            </div>
                            <form class="mt-4 flex flex-wrap items-end gap-2 border-t border-line pt-4" data-form="owner-password" data-id="${o.id}">
                                <label class="field grow">${t('Owner who forgot their password: their email')}<input type="email" name="email" maxlength="255" required></label>
                                <button class="btn">${t('Give a new password')}</button>
                            </form>
                        </details>`)}</div>`
                : html`<p class="text-muted">${t("No businesses yet. Open the first one below.")}</p>`}
            <details class="border-t border-line pt-3"><summary class="btn btn-small w-fit">${t("Open a business")}</summary>
                <form class="grid gap-3 pt-4 sm:grid-cols-2" data-form="organization">
                    <label class="field">${t("Business name")}<input name="name" maxlength="120" required></label>
                    <label class="field">${t('Short name for its address (/b/…)')}<input name="slug" maxlength="60" pattern="[a-z0-9]+(-[a-z0-9]+)*" placeholder="atlas-barbers" required></label>
                    <label class="field">${t("Owner's name")}<input name="owner_name" maxlength="120" required></label>
                    <label class="field">${t("Owner's email")}<input type="email" name="owner_email" maxlength="255" required></label>
                    <label class="field">${t("Time zone")}<input name="timezone" value="Asia/Tashkent" required></label>
                    <label class="field">${t('Industry template')}<select name="industry">${option('', t('No template'))}${data.industries.map((industry) => option(industry.key, industry.name))}</select></label>
                    <label class="field">${t("Default language")}<select name="default_locale">${option('uz', t('Uzbek'))}${option('ru', t('Russian'))}${option('en', t('English'))}</select></label>
                    <button class="btn btn-primary sm:col-span-2 sm:w-fit">${t("Open business")}</button>
                </form>
            </details>`)}

        ${panel(t('Telegram bots'), html`
            <p class="text-muted">${t("A business uses its own bot if it has one, otherwise the shared bot. After adding a bot, connect it so Telegram starts delivering its messages here.")}</p>
            ${data.bots.length
                ? html`<div class="overflow-x-auto"><table class="rows">
                        <thead><tr><th>${t("Bot")}</th><th>${t("Serves")}</th><th>${t("State")}</th><th></th></tr></thead>
                        <tbody>${data.bots.map((b) => html`<tr>
                            <td class="font-semibold">@${b.username}</td>
                            <td>${b.organization ?? t('Every business without its own bot')}</td>
                            <td>${b.is_active ? html`<span class="badge badge-good">${t("On")}</span>` : html`<span class="badge">${t("Off")}</span>`}</td>
                            <td><div class="flex flex-wrap justify-end gap-2">
                                ${b.is_active && html`<button class="btn btn-small btn-primary" data-action="connect" data-id="${b.public_id}">${t("Connect to Telegram")}</button>`}
                                <button class="btn btn-small ${b.is_active ? 'btn-danger' : ''}" data-action="toggle" data-id="${b.public_id}" data-active="${String(!b.is_active)}">${b.is_active ? t('Switch off') : t('Switch on')}</button>
                            </div></td>
                        </tr>`)}</tbody>
                    </table></div>`
                : html`<p class="text-muted">${t("No bots yet.")}</p>`}
            <details class="border-t border-line pt-3"><summary class="btn btn-small w-fit">${t("Add a bot")}</summary>
                <form class="grid gap-3 pt-4 sm:grid-cols-2" data-form="bot" autocomplete="off">
                    <label class="field">${t("Serves")}<select name="organization_id">${option('', t('Every business without its own bot'))}${data.organizations.map((o) => option(o.id, o.name))}</select></label>
                    <label class="field">${t("Bot username, without @")}<input name="username" maxlength="32" placeholder="atlas_barbers_bot" required></label>
                    <label class="field sm:col-span-2">${t("Token from BotFather")}<input type="password" name="token" autocomplete="off" required></label>
                    <p class="text-muted sm:col-span-2">${t("The token is stored encrypted and is never shown again.")}</p>
                    <button class="btn btn-primary sm:col-span-2 sm:w-fit">${t("Add bot")}</button>
                </form>
            </details>`)}`;
}

async function load() {
    data = await api('platform');
    render();
}

/** Runs one action, reports the outcome, and reloads the lists. */
async function run(control, action, done) {
    control.disabled = true;
    issued = null;
    reset = null;
    try {
        await action();
        flash(done);
        await load();
    } catch (error) {
        flash(error.message, 'bad');
        control.disabled = false;
    }
}

const FORMS = {
    'owner-password': (form, button) => run(button, async () => {
        const answer = await api(`platform/organizations/${form.dataset.id}/owner-password`, { method: 'POST', body: { email: form.email.value.trim() } });
        reset = { email: answer.email, password: answer.temporary_password };
    }, t('New password issued.')),
    plan: (form, button) => run(button, () => api(`platform/organizations/${form.dataset.id}`, { method: 'PATCH', body: {
        billing_plan: form.plan.value,
        billing_price_minor: form.plan.value === 'paid' ? toMinor(form.price.value) : 0,
    } }), t('Plan saved.')),
    payment: (form, button) => run(button, () => api(`platform/organizations/${form.dataset.id}/subscription-payments`, { method: 'POST', body: {
        amount_minor: toMinor(form.amount.value),
        months: Number(form.months.value),
        method: form.method.value,
        note: form.note.value.trim() || null,
    } }), t('Payment recorded. The paid period is extended.')),
    organization: (form, button) => run(button, async () => {
        const opened = await api('platform/organizations', { method: 'POST', body: {
            name: form.name.value.trim(),
            slug: form.slug.value.trim(),
            owner_name: form.owner_name.value.trim(),
            owner_email: form.owner_email.value.trim(),
            timezone: form.timezone.value.trim(),
            default_locale: form.default_locale.value,
            industry: form.industry.value || null,
        } });
        if (opened.temporary_password) issued = { name: opened.organization.name, email: opened.owner_email, password: opened.temporary_password };
    }, t('Business opened.')),
    bot: (form, button) => run(button, () => api('platform/bots', { method: 'POST', body: {
        organization_id: form.organization_id.value ? Number(form.organization_id.value) : null,
        username: form.username.value.trim().replace(/^@/, ''),
        token: form.token.value.trim(),
    } }), t('Bot added. Connect it to Telegram to start receiving messages.')),
};

const ACTIONS = {
    connect: (button) => run(button, () => api(`platform/bots/${button.dataset.id}/connect`, { method: 'POST' }), t('Connected. Telegram now delivers this bot’s messages here.')),
    toggle: (button) => run(button, () => api(`platform/bots/${button.dataset.id}`, { method: 'PATCH', body: { is_active: button.dataset.active === 'true' } }), t('Bot updated.')),
};

view.addEventListener('submit', (event) => {
    event.preventDefault();
    FORMS[event.target.dataset.form](event.target, event.target.querySelector('button.btn-primary'));
});

view.addEventListener('click', (event) => {
    const button = event.target.closest('[data-action]');
    if (button) ACTIONS[button.dataset.action](button);
});

load().catch((error) => {
    view.innerHTML = html`<p class="notice notice-bad" role="alert">${error.message}</p>`;
});
