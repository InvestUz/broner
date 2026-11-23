/*
 * Organization administration, shown to owners as the Admin tab of the staff
 * workspace: the business itself, places, services, staff, online payments
 * and notification switches. Reads and writes organizations/{org}/admin.
 */
import { api, html, icon, money, shortDate, subscriptionBadge, t } from './lib.js';

const ROLE_NAMES = { owner: t('Owner'), manager: t('Manager'), employee: t('Employee') };
const EVENT_NAMES = {
    booking_created: t('Booking created'),
    booking_confirmed: t('Booking confirmed'),
    booking_reminder: t('Reminder before a visit'),
    booking_cancelled: t('Booking cancelled'),
    booking_approval_requested: t('Booking needs approval'),
    booking_completed: t('Visit completed'),
    payment_succeeded: t('Payment received'),
    payment_failed: t('Payment failed'),
    employee_late_arrival: t('Employee late for a shift'),
    task_assigned: t('Task given'),
    task_overdue: t('Task overdue'),
    daily_report_generated: t('Daily report'),
};
const CHANNEL_NAMES = { telegram: t('Telegram'), email: t('Email'), sms: t('SMS'), web: t('Website') };

export function createAdmin({ base, org, state, panel, empty, toMinor, me }) {
    const path = `${base}/admin`;
    let data;

    const checkbox = (name, label, checked) => html`
        <label class="flex items-center gap-2 text-sm font-medium"><input type="checkbox" name="${name}" class="size-4" ${checked ? 'checked' : ''}> ${label}</label>`;
    const option = (value, label, selected) => html`<option value="${value}" ${selected ? 'selected' : ''}>${label}</option>`;
    const placeOptions = (selected, emptyLabel) => html`
        ${option('', emptyLabel, selected === null)}
        ${data.branches.map((b) => option(b.id, b.name + (b.is_active ? '' : ` (${t('closed')})`), b.id === selected))}`;
    const roleOptions = (selected) => html`${Object.entries(ROLE_NAMES).map(([value, label]) => option(value, label, value === selected))}`;
    const off = (active) => (active ? '' : html`<span class="badge">${t("Off")}</span>`);
    /** An existing record: a summary line that opens into its form. */
    const entry = (summary, form) => html`
        <details class="border-t border-line pt-3 first:border-0 first:pt-0">
            <summary class="flex cursor-pointer flex-wrap items-center justify-between gap-3">${summary}</summary>
            <div class="pt-4">${form}</div>
        </details>`;
    const adding = (label, form) => html`
        <details class="border-t border-line pt-3"><summary class="btn btn-small w-fit">${label}</summary><div class="pt-4">${form}</div></details>`;

    const branchFields = (b) => html`
        <label class="field">${t("Name")}<input name="name" maxlength="120" value="${b?.name ?? ''}" required></label>
        <label class="field">${t("Address")}<input name="address" maxlength="255" value="${b?.address ?? ''}"></label>
        <label class="field">${t("Opens")}<input type="time" name="opens_at" value="${b?.opens_at ?? '09:00'}" required></label>
        <label class="field">${t("Closes")}<input type="time" name="closes_at" value="${b?.closes_at ?? '18:00'}" required></label>
        ${checkbox('is_active', t('Open for bookings'), b?.is_active ?? true)}`;

    const serviceFields = (s) => html`
        <label class="field sm:col-span-2">${t("Name")}<input name="name" maxlength="120" value="${s?.name ?? ''}" required></label>
        <label class="field">${t("Length, minutes")}<input type="number" name="duration_minutes" min="5" max="720" step="5" value="${s?.duration_minutes ?? 60}" required></label>
        <label class="field">${t('Price, :currency', { currency: org.currency })}<input name="price" inputmode="decimal" value="${s ? s.price_minor / 100 : ''}" required></label>
        ${data.customer_payments && html`<label class="field">${t('Deposit to confirm, :currency', { currency: org.currency })}<input name="deposit" inputmode="decimal" value="${s ? s.deposit_minor / 100 : 0}" required></label>`}
        ${checkbox('is_active', t('Offered to customers'), s?.is_active ?? true)}`;

    const staffFields = (m) => html`
        <label class="field">${t("Role")}<select name="role">${roleOptions(m?.role ?? 'employee')}</select></label>
        <label class="field">${t("Place")}<select name="branch_id">${placeOptions(m?.branch_id ?? null, t('All places'))}</select></label>
        <label class="field">${t("Commission, % of what they bring in")}<input name="commission" inputmode="decimal" value="${m ? m.commission_bps / 100 : 0}" required></label>`;

    async function view() {
        data = await api(path);
        const o = data.organization;
        const tezcheckHere = data.payment_accounts.filter((a) => a.provider === 'tezcheck');

        return html`
            ${state.adminSecret && html`
                <div class="notice notice-good grid gap-1" role="status">
                    <span>${t(':name can now sign in with :email and this temporary password. It is shown only now; ask them to change it after signing in.', { name: state.adminSecret.name, email: state.adminSecret.email })}</span>
                    <code class="tabular-nums text-lg font-bold select-all">${state.adminSecret.password}</code>
                </div>`}

            ${panel(t('Subscription'), html`
                <div class="flex flex-wrap items-center gap-x-6 gap-y-2">
                    ${subscriptionBadge(data.subscription)}
                    ${data.subscription.plan === 'paid'
                        ? html`<span>${t(':amount a month', { amount: money(data.subscription.monthly_price_minor, org.currency) })}</span>
                               <span class="text-muted">${data.subscription.paid_until ? t('paid until :date', { date: shortDate(data.subscription.paid_until) }) : ''}</span>`
                        : html`<span class="text-muted">${t('Your business uses Broner at no charge.')}</span>`}
                </div>
                ${data.subscription.status === 'grace' && html`<p class="notice notice-bad">${t('Your paid period has ended. Pay within :days days to keep taking bookings.', { days: data.subscription.grace_days })}</p>`}
                ${data.subscription.status === 'suspended' && html`<p class="notice notice-bad">${t('Your subscription is not paid, so customers cannot make new bookings. Pay to switch booking back on.')}</p>`}
                ${data.subscription.plan === 'paid' && (data.subscription.online_payment_available
                    ? html`<div class="grid gap-2">
                            <span class="label">${t('Pay online')}</span>
                            <div class="flex flex-wrap gap-2">${[1, 3, 6, 12].map((months) => html`
                                <button class="btn" data-action="subscription-pay" data-months="${months}">${t(':months mo · :amount', { months, amount: money(data.subscription.monthly_price_minor * months, org.currency) })}</button>`)}
                            </div>
                            <span class="text-muted">${t('You pay on the payment provider’s page. The paid period is extended as soon as the provider confirms the payment.')}</span>
                        </div>`
                    : html`<p class="text-muted">${t('To pay, contact Broner. Your payment appears here once Broner records it.')}</p>`)}
                ${data.subscription.payments.length > 0 && html`<div class="overflow-x-auto"><table class="rows">
                    <thead><tr><th>${t('Paid on')}</th><th>${t('Covers')}</th><th>${t('How it was paid')}</th><th class="num">${t('Amount')}</th></tr></thead>
                    <tbody>${data.subscription.payments.map((p) => html`<tr>
                        <td>${shortDate(p.paid_on)}</td><td>${shortDate(p.period_from)} – ${shortDate(p.period_to)}</td>
                        <td>${t({ bank_transfer: 'Bank transfer', cash: 'Cash', card: 'Card', online: 'Online', other: 'Other' }[p.method] ?? p.method)}</td>
                        <td class="num font-semibold">${money(p.amount_minor, org.currency)}</td></tr>`)}</tbody>
                </table></div>`}`)}

            ${data.services.length === 0 && panel(t('Start from a template'), html`
                <p class="measure text-muted">${t('Pick your kind of business. You get a first place with usual hours and the usual services. Prices are examples: change them to yours.')}</p>
                <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">${data.industries.map((industry) => html`
                    <article class="grid content-start gap-3 rounded-xl border border-line p-4">
                        <span class="flex items-center gap-2 font-semibold">${icon(industry.icon)}${industry.name}</span>
                        <ul class="grid gap-1">${industry.services.map((sv) => html`
                            <li class="flex items-baseline justify-between gap-3"><span>${sv.name}</span><span class="label whitespace-nowrap">${money(sv.price_minor, org.currency)}</span></li>`)}</ul>
                        <button class="btn btn-small w-fit" data-action="apply-template" data-key="${industry.key}">${t('Use this template')}</button>
                    </article>`)}
                </div>`)}

            ${panel(t('Business'), html`
                <form class="grid gap-3 sm:grid-cols-2" data-form="admin-organization">
                    <label class="field">${t("Name")}<input name="name" maxlength="120" value="${o.name}" required></label>
                    <label class="field">${t("Time zone")}<input name="timezone" value="${o.timezone}" required></label>
                    <label class="field">${t("Language for customers who have not chosen one")}
                        <select name="default_locale">${[['uz', t('Uzbek')], ['ru', t('Russian')], ['en', t('English')]].map(([v, l]) => option(v, l, v === o.default_locale))}</select></label>
                    <div class="grid content-end gap-1">
                        ${checkbox('require_booking_approval', t('A manager approves each booking'), o.require_booking_approval)}
                        ${data.customer_payments && html`<span class="text-muted">${t("Applies to services without a deposit. With a deposit, paying it confirms the booking.")}</span>`}
                    </div>
                    <button class="btn btn-primary sm:col-span-2 sm:w-fit">${t("Save business")}</button>
                </form>
                <p class="text-muted">${t("Your booking page:")} <a class="underline" href="/b/${o.slug}">${window.location.origin}/b/${o.slug}</a></p>`)}

            ${panel(t('Places'), html`<div class="grid gap-3">
                ${data.branches.map((b) => entry(
                    html`<span><span class="font-semibold">${b.name}</span> <span class="text-muted">${b.address ?? ''} · ${b.opens_at}–${b.closes_at}</span></span>${off(b.is_active)}`,
                    html`<form class="grid gap-3 sm:grid-cols-2" data-form="admin-branch" data-id="${b.id}">${branchFields(b)}<button class="btn btn-primary sm:col-span-2 sm:w-fit">${t("Save place")}</button></form>`,
                ))}
                ${adding(t('Add a place'), html`<form class="grid gap-3 sm:grid-cols-2" data-form="admin-branch">${branchFields()}<button class="btn btn-primary sm:col-span-2 sm:w-fit">${t("Add place")}</button></form>`)}
            </div>`)}

            ${panel(t('Services'), html`<div class="grid gap-3">
                ${data.services.map((s) => entry(
                    html`<span><span class="font-semibold">${s.name}</span> <span class="text-muted">${s.duration_minutes} ${t('min')} · ${money(s.price_minor, org.currency)}${data.customer_payments && s.deposit_minor ? ` · ${t('deposit')} ${money(s.deposit_minor, org.currency)}` : ''}</span></span>${off(s.is_active)}`,
                    html`<form class="grid gap-3 sm:grid-cols-2" data-form="admin-service" data-id="${s.id}">${serviceFields(s)}<button class="btn btn-primary sm:col-span-2 sm:w-fit">${t("Save service")}</button></form>`,
                ))}
                ${data.services.length > 0 && adding(t('Add services from a template'), html`
                    <form class="flex flex-wrap items-end gap-3" data-form="admin-template">
                        <label class="field grow">${t('Industry template')}<select name="industry">${data.industries.map((industry) =>
                            option(industry.key, `${industry.name} · ${industry.services.length}`, industry.key === data.organization.industry))}</select></label>
                        <button class="btn btn-primary">${t('Add services')}</button>
                    </form>
                    <p class="pt-2 text-muted">${t('Only services you do not have yet are added. Nothing you already have is changed.')}</p>`)}
                ${adding(t('Add a service'), html`<form class="grid gap-3 sm:grid-cols-2" data-form="admin-service">${serviceFields()}<button class="btn btn-primary sm:col-span-2 sm:w-fit">${t("Add service")}</button></form>`)}
            </div>`)}

            ${panel(t('Staff'), html`<div class="grid gap-3">
                ${data.staff.map((m) => entry(
                    html`<span><span class="font-semibold">${m.name}</span> <span class="text-muted">${m.email} · ${t(ROLE_NAMES[m.role])} · ${data.branches.find((b) => b.id === m.branch_id)?.name ?? t('All places')}</span></span>${off(m.is_active)}`,
                    html`<form class="grid gap-3 sm:grid-cols-3" data-form="admin-staff" data-id="${m.id}">
                            ${staffFields(m)}
                            ${checkbox('is_active', t('Works here'), m.is_active)}
                            <button class="btn btn-primary sm:col-span-3 sm:w-fit">${t("Save")}</button>
                        </form>
                        ${m.id !== me && m.is_active && html`
                            <div class="flex flex-wrap items-center gap-3 border-t border-line pt-3 mt-3">
                                <button type="button" class="btn btn-small" data-action="staff-password" data-id="${m.id}">${t('Give a new password')}</button>
                                <span class="text-muted">${t('For when they forgot theirs. They are signed out everywhere.')}</span>
                            </div>`}`,
                ))}
                ${adding(t('Add a person'), html`<form class="grid gap-3 sm:grid-cols-3" data-form="admin-staff">
                    <label class="field">${t("Full name")}<input name="name" maxlength="120" required></label>
                    <label class="field sm:col-span-2">${t("Email they will sign in with")}<input type="email" name="email" maxlength="255" required></label>
                    ${staffFields()}
                    <button class="btn btn-primary sm:col-span-3 sm:w-fit">${t("Add person")}</button>
                </form>`)}
            </div>`)}

            ${data.customer_payments && panel(t('Online payments'), html`<div class="grid gap-3">
                ${data.payment_accounts.length === 0 && empty(t('No payment provider is connected, so customers can only pay at the visit.'))}
                ${data.payment_accounts.map((a) => entry(
                    html`<span><span class="font-semibold uppercase">${a.provider}</span>
                            <span class="text-muted">${data.branches.find((b) => b.id === a.branch_id)?.name ?? t('All places')} · ${a.mode === 'live' ? t('Real payments') : t('Test payments')}</span></span>
                         ${a.is_active ? html`<span class="badge badge-good">${t("On")}</span>` : html`<span class="badge">${t("Off")}</span>`}`,
                    html`<form class="grid gap-3 sm:grid-cols-2" data-form="admin-account" data-id="${a.public_id}" autocomplete="off">
                            <label class="field sm:col-span-2">${t("Address to enter in the provider's dashboard for payment notices")}
                                <input readonly value="${a.webhook_url}" onclick="this.select()"></label>
                            <label class="field">${t('New API key (leave empty to keep the current one)')}<input type="password" name="api_key" autocomplete="off"></label>
                            <label class="field">${t('New webhook secret (the current one keeps working too)')}<input type="password" name="webhook_secret" autocomplete="off"></label>
                            ${checkbox('is_active', t('Take online payments through this account'), a.is_active)}
                            <button class="btn btn-primary sm:col-span-2 sm:w-fit">${t("Save account")}</button>
                        </form>`,
                ))}
                ${adding(tezcheckHere.length ? t('Connect another TEZCHECK account') : t('Connect TEZCHECK'), html`
                    <form class="grid gap-3 sm:grid-cols-2" data-form="admin-account" autocomplete="off">
                        <label class="field">${t("Used for")}<select name="branch_id">${placeOptions(null, t('All places'))}</select></label>
                        <label class="field">${t("Payments")}<select name="mode">${option('live', t('Real payments'), true)}${option('test', t('Test payments'), false)}</select></label>
                        <label class="field">${t("API key")}<input type="password" name="api_key" autocomplete="off" minlength="8" required></label>
                        <label class="field">${t("Webhook secret")}<input type="password" name="webhook_secret" autocomplete="off" minlength="8" required></label>
                        <label class="field">${t('Cash desk code (optional)')}<input name="cash_desk_code" maxlength="64"></label>
                        <div class="grid content-end">${checkbox('sign_requests', t('Sign requests to the provider'), false)}</div>
                        <p class="text-muted sm:col-span-2">${t("Both secrets come from your TEZCHECK dashboard. They are stored encrypted and are never shown again.")}</p>
                        <button class="btn btn-primary sm:col-span-2 sm:w-fit">${t("Connect account")}</button>
                    </form>`)}
            </div>`)}

            ${panel(t('Notifications'), html`
                <p class="text-muted">${t("Each switch takes effect at once. A message is only sent where the person can be reached: Telegram needs a linked account, email needs an address.")}</p>
                <div class="overflow-x-auto"><table class="rows">
                    <thead><tr><th>${t("When")}</th>${data.notification_channels.map((channel) => html`<th>${CHANNEL_NAMES[channel]}</th>`)}</tr></thead>
                    <tbody>${data.notifications.filter((row) => data.customer_payments || row.event !== 'payment_failed').map((row) => html`<tr>
                        <td class="font-semibold">${EVENT_NAMES[row.event] ?? row.event}</td>
                        ${data.notification_channels.map((channel) => html`<td>
                            <input type="checkbox" class="size-5" data-notify="${row.event}" data-channel="${channel}" ${row.channels[channel] ? 'checked' : ''}
                                aria-label="${EVENT_NAMES[row.event] ?? row.event} by ${CHANNEL_NAMES[channel]}"></td>`)}
                    </tr>`)}</tbody>
                </table></div>`)}`;
    }

    const save = (collection, form, body) => api(`${path}/${collection}${form.dataset.id ? `/${form.dataset.id}` : ''}`, { method: form.dataset.id ? 'PATCH' : 'POST', body });
    const staffBody = (form) => ({
        role: form.role.value,
        branch_id: form.branch_id.value ? Number(form.branch_id.value) : null,
        commission_bps: toMinor(form.commission.value),
    });

    const forms = {
        'admin-organization': {
            done: t('Business saved.'),
            action: (form) => api(`${path}/organization`, { method: 'PATCH', body: {
                name: form.name.value.trim(),
                timezone: form.timezone.value.trim(),
                default_locale: form.default_locale.value,
                require_booking_approval: form.require_booking_approval.checked,
            } }),
        },
        'admin-branch': {
            done: t('Place saved.'),
            action: (form) => save('branches', form, {
                name: form.name.value.trim(),
                address: form.address.value.trim() || null,
                opens_at: form.opens_at.value,
                closes_at: form.closes_at.value,
                is_active: form.is_active.checked,
            }),
        },
        'admin-service': {
            done: t('Service saved.'),
            action: (form) => save('services', form, {
                name: form.name.value.trim(),
                duration_minutes: Number(form.duration_minutes.value),
                price_minor: toMinor(form.price.value),
                ...(form.deposit ? { deposit_minor: toMinor(form.deposit.value) } : {}),
                is_active: form.is_active.checked,
            }),
        },
        'admin-staff': {
            done: t('Staff list saved.'),
            action: async (form) => {
                state.adminSecret = null;
                if (form.dataset.id) return save('staff', form, { ...staffBody(form), is_active: form.is_active.checked });

                const added = await save('staff', form, { ...staffBody(form), name: form.name.value.trim(), email: form.email.value.trim() });
                if (added.temporary_password) {
                    state.adminSecret = { name: added.staff.name, email: added.staff.email, password: added.temporary_password };
                }
                return added;
            },
        },
        'admin-account': {
            done: t('Payment account saved.'),
            action: (form) => save('payment-accounts', form, form.dataset.id
                ? { is_active: form.is_active.checked, api_key: form.api_key.value || null, webhook_secret: form.webhook_secret.value || null }
                : {
                    branch_id: form.branch_id.value ? Number(form.branch_id.value) : null,
                    mode: form.mode.value,
                    api_key: form.api_key.value,
                    webhook_secret: form.webhook_secret.value,
                    cash_desk_code: form.cash_desk_code.value.trim() || null,
                    sign_requests: form.sign_requests.checked,
                }),
        },
    };

    /** A notification switch saves itself; on failure it flips back. */
    async function toggleNotification(input, flash) {
        try {
            await api(`${path}/notifications`, { method: 'PUT', body: { event: input.dataset.notify, channel: input.dataset.channel, enabled: input.checked } });
        } catch (error) {
            input.checked = !input.checked;
            flash(error.message, 'bad');
        }
    }

    /** Buttons of this tab that are not forms. Each returns a promise; the workspace reports failures. */
    const templateDone = ({ services_added: services, branches_added: places }) => (services + places === 0
        ? t('Everything in this template is already there.')
        : t('Added from the template: :services services, :places places.', { services, places }));

    const actions = {
        'apply-template': async (button) => api(`${path}/template`, { method: 'POST', body: { industry: button.dataset.key } }),
        'staff-password': async (button) => {
            const issued = await api(`${path}/staff/${button.dataset.id}/password`, { method: 'POST' });
            state.adminSecret = { name: issued.staff.name, email: issued.staff.email, password: issued.temporary_password };
        },
        'subscription-pay': async (button) => {
            const { invoice } = await api(`${path}/subscription/checkout`, { method: 'POST', body: {
                months: Number(button.dataset.months),
                return_url: `${window.location.origin}/staff/${org.slug}?tab=admin`,
            } });
            if (!invoice.payment_url) throw new Error(t('The payment page is not ready yet. Try again in a minute.'));
            window.location.assign(invoice.payment_url);
            return new Promise(() => {}); // leaving the page
        },
    };

    actions['apply-template'].done = templateDone;
    forms['admin-template'] = { done: templateDone, action: (form) => api(`${path}/template`, { method: 'POST', body: { industry: form.industry.value } }) };

    return { view, forms, actions, toggleNotification };
}
