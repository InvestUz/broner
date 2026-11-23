import ICONS from '../icons.json';
/*
 * Shared by every page script: escaping templates, the API client, and
 * formatting of money and of times in the organization's time zone.
 */

const I18N = window.BRONER ?? { locale: 'en', messages: {} };
const INTL_LOCALES = { uz: 'uz-Latn-UZ', ru: 'ru-RU', en: 'en-GB' };
const intlLocale = INTL_LOCALES[I18N.locale] ?? 'en-GB';

/**
 * Translate interface text. The English sentence is the key, as with Laravel's
 * JSON translations; a sentence with no translation is shown in English.
 * Placeholders are written :name and filled from `values`.
 */
export function t(text, values = {}) {
    const translated = I18N.messages[text] ?? text;
    return Object.entries(values).reduce((out, [key, value]) => out.replaceAll(`:${key}`, String(value)), translated);
}

/** A Lucide icon as inline SVG markup. */
export function icon(name) {
    return new Markup(`<svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${ICONS[name] ?? ''}</svg>`);
}

class Markup {
    constructor(value) {
        this.value = value;
    }

    toString() {
        return this.value;
    }
}

const ESCAPES = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' };

export function escapeHtml(value) {
    return String(value ?? '').replace(/[&<>"']/g, (char) => ESCAPES[char]);
}

/** Tagged template: every interpolated value is escaped unless it is itself the result of html``. */
export function html(strings, ...values) {
    const render = (value) => {
        if (value instanceof Markup) return value.value;
        if (Array.isArray(value)) return value.map(render).join('');
        if (value === false || value === null || value === undefined) return '';
        return escapeHtml(value);
    };

    return new Markup(strings.reduce((out, part, i) => out + part + (i < values.length ? render(values[i]) : ''), ''));
}

export class ApiError extends Error {
    constructor(message, status, code) {
        super(message);
        this.status = status;
        this.code = code;
    }
}

function xsrfToken() {
    const match = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]+)/);
    return match ? decodeURIComponent(match[1]) : '';
}

/** Calls /api/v1. Rejects with an ApiError carrying a message fit to show to the person. */
export async function api(path, { method = 'GET', body, query } = {}) {
    const url = new URL(`/api/v1/${path}`, window.location.origin);
    Object.entries(query ?? {}).forEach(([key, value]) => value !== undefined && value !== '' && url.searchParams.set(key, value));

    let response;
    try {
        response = await fetch(url, {
            method,
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'X-XSRF-TOKEN': xsrfToken(),
                ...(body ? { 'Content-Type': 'application/json' } : {}),
            },
            body: body ? JSON.stringify(body) : undefined,
        });
    } catch {
        throw new ApiError(t('No connection. Check the network and try again.'), 0, 'network');
    }

    const data = await response.json().catch(() => ({}));
    if (response.ok) return data;

    if (response.status === 401 && window.location.pathname.startsWith('/staff')) {
        window.location.assign('/staff/login');
    }
    if (response.status === 419) {
        throw new ApiError(t('This page has been open too long. Reload it and try again.'), 419, 'session.expired');
    }

    const firstFieldError = data.errors ? Object.values(data.errors)[0]?.[0] : null;
    throw new ApiError(
        t(data.error?.message ?? firstFieldError ?? data.message ?? 'Something went wrong. Try again.'),
        response.status,
        data.error?.code ?? 'error',
    );
}

/** Minor units (tiyin) to a readable amount: 15000000, 'UZS' -> "150 000 UZS". */
export function money(minor, currency) {
    const whole = Math.trunc(minor / 100);
    const cents = Math.abs(minor % 100);
    const grouped = String(whole).replace(/\B(?=(\d{3})+(?!\d))/g, ' ');
    return `${grouped}${cents ? `.${String(cents).padStart(2, '0')}` : ''} ${currency}`;
}

/* Browsers ship no Uzbek date names, so they are spelled out here. */
const UZ_DAYS = ['Yak', 'Dush', 'Sesh', 'Chor', 'Pay', 'Jum', 'Shan'];
const UZ_DAYS_LONG = ['Yakshanba', 'Dushanba', 'Seshanba', 'Chorshanba', 'Payshanba', 'Juma', 'Shanba'];
const UZ_MONTHS = ['yan', 'fev', 'mar', 'apr', 'may', 'iyn', 'iyl', 'avg', 'sen', 'okt', 'noy', 'dek'];
const UZ_MONTHS_LONG = ['yanvar', 'fevral', 'mart', 'aprel', 'may', 'iyun', 'iyul', 'avgust', 'sentabr', 'oktabr', 'noyabr', 'dekabr'];
const uzbek = I18N.locale === 'uz';

/** Formatters bound to one time zone, so times read as the business sees them wherever the browser is. */
export function clock(timeZone) {
    const format = (options) => new Intl.DateTimeFormat(intlLocale, { timeZone, ...options });
    const time = format({ hour: '2-digit', minute: '2-digit', hourCycle: 'h23' });
    const day = format({ weekday: 'short', day: 'numeric', month: 'short' });
    const longDay = format({ weekday: 'long', day: 'numeric', month: 'long' });
    /** "Jum, 20-noy": weekday, day and month of an instant in this zone, in Uzbek. */
    const uzDate = (iso, days, months) => {
        const [y, m, d] = key.format(new Date(iso)).split('-').map(Number);
        return `${days[new Date(Date.UTC(y, m - 1, d)).getUTCDay()]}, ${d}-${months[m - 1]}`;
    };
    const key = new Intl.DateTimeFormat('en-CA', { timeZone, year: 'numeric', month: '2-digit', day: '2-digit' });

    return {
        time: (iso) => time.format(new Date(iso)),
        day: (iso) => (uzbek ? uzDate(iso, UZ_DAYS, UZ_MONTHS) : day.format(new Date(iso))),
        longDay: (iso) => (uzbek ? uzDate(iso, UZ_DAYS_LONG, UZ_MONTHS_LONG) : longDay.format(new Date(iso))),
        /** YYYY-MM-DD of an instant in this zone. */
        dateKey: (date = new Date()) => key.format(date),
        /** The next `count` local dates starting today, as { key, weekday, dayOfMonth }. */
        upcomingDays(count) {
            const noonToday = new Date(`${key.format(new Date())}T12:00:00Z`);
            return Array.from({ length: count }, (_, i) => {
                const date = new Date(noonToday.getTime() + i * 86_400_000);
                return {
                    key: date.toISOString().slice(0, 10),
                    weekday: uzbek ? UZ_DAYS[date.getUTCDay()] : new Intl.DateTimeFormat(intlLocale, { timeZone: 'UTC', weekday: 'short' }).format(date),
                    dayOfMonth: date.getUTCDate(),
                    month: uzbek ? UZ_MONTHS[date.getUTCMonth()] : new Intl.DateTimeFormat(intlLocale, { timeZone: 'UTC', month: 'short' }).format(date),
                };
            });
        },
        /** "2026-11-21T09:00" as wall-clock time in this zone -> ISO instant. */
        toIso(local) {
            const [y, mo, d, h, mi] = local.split(/[-T:]/).map(Number);
            const asUtc = Date.UTC(y, mo - 1, d, h, mi);
            const parts = Object.fromEntries(
                new Intl.DateTimeFormat('en-US', {
                    timeZone, hourCycle: 'h23', year: 'numeric', month: 'numeric', day: 'numeric', hour: 'numeric', minute: 'numeric',
                }).formatToParts(new Date(asUtc)).map((part) => [part.type, Number(part.value)]),
            );
            const offset = Date.UTC(parts.year, parts.month - 1, parts.day, parts.hour, parts.minute) - asUtc;
            return new Date(asUtc - offset).toISOString();
        },
    };
}

const STATUS_WORDS = {
    pending: [t('Not confirmed yet'), 'wait'],
    confirmed: [t('Confirmed'), 'good'],
    completed: [t('Completed'), ''],
    cancelled: [t('Cancelled'), 'bad'],
    unpaid: [t('Not paid'), ''],
    deposit_paid: [t('Deposit paid'), 'good'],
    partially_paid: [t('Partly paid'), 'wait'],
    paid: [t('Paid'), 'good'],
    refunded: [t('Refunded'), ''],
    assigned: [t('To do'), 'wait'],
    in_progress: [t('In progress'), 'wait'],
    done: [t('Done'), 'good'],
    present: [t('Present'), 'good'],
    late: [t('Late'), 'bad'],
    absent: [t('Absent'), 'bad'],
    expected: [t('Expected'), ''],
};

/** A status as a small badge. */
export function stamp(status) {
    const [word, tone] = STATUS_WORDS[status] ?? [status, ''];
    return html`<span class="badge ${tone ? `badge-${tone}` : ''}">${word}</span>`;
}

/** A subscription state as a badge. */
export function subscriptionBadge(subscription) {
    const tones = { free: '', active: 'good', grace: 'wait', suspended: 'bad' };
    const words = { free: t('Free'), active: t('Paid up'), grace: t('Payment overdue'), suspended: t('Suspended') };
    return html`<span class="badge ${tones[subscription.status] ? `badge-${tones[subscription.status]}` : ''}">${words[subscription.status]}</span>`;
}

/** YYYY-MM-DD as a short date in the page language. */
export function shortDate(ymd) {
    const [y, m, d] = ymd.split('-');
    return `${d}.${m}.${y}`;
}

/** Runs an action from a button: disables it while pending and shows a failure next to it. */
export async function act(button, action, noticeElement) {
    if (noticeElement) noticeElement.hidden = true;
    button.disabled = true;
    try {
        return await action();
    } catch (error) {
        if (noticeElement) {
            noticeElement.textContent = error.message;
            noticeElement.className = 'notice notice-bad';
            noticeElement.hidden = false;
        } else {
            throw error;
        }
        return undefined;
    } finally {
        button.disabled = false;
    }
}
