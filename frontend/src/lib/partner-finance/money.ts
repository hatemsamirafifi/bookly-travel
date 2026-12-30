export type UtcRangeValidationResult =
  | 'valid'
  | 'paired_required'
  | 'invalid_date'
  | 'order_invalid'
  | 'range_too_large';

const ISO_DATE_RE = /^\d{4}-\d{2}-\d{2}$/;
const INTEGER_STRING_RE = /^-?\d+$/;
const CURRENCY_CODE_RE = /^[A-Z]{3}$/;
const KNOWN_CURRENCIES = new Set(Intl.supportedValuesOf('currency'));
const DISALLOWED_CONTROL_RE = /[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/;

export const MAX_FINANCE_RANGE_DAYS = 366;
export const DEFAULT_FINANCE_WINDOW_DAYS = 30;
const MS_PER_DAY = 86_400_000;

export function formatMinorDecimalShift(
  amountMinor: string | null,
  exponent: number | null,
): string | null {
  if (
    typeof amountMinor !== 'string' || !INTEGER_STRING_RE.test(amountMinor) ||
    exponent === null || !Number.isInteger(exponent) || exponent < 0 || exponent > 9
  ) {
    return null;
  }

  const digits = amountMinor.replace(/^-?0*(?=\d)/, '').replace(/^-/, '');
  const sign = amountMinor.startsWith('-') && digits !== '0' ? '-' : '';
  if (exponent === 0) return `${sign}${digits}`;

  const padded = digits.padStart(exponent + 1, '0');
  return `${sign}${padded.slice(0, -exponent)}.${padded.slice(-exponent)}`;
}

export function formatBasisPoints(rateBps: number | string | null | undefined): string | null {
  if (rateBps == null || (typeof rateBps === 'number' && !Number.isSafeInteger(rateBps))) {
    return null;
  }
  const decimal = formatMinorDecimalShift(String(rateBps), 2);
  return decimal === null ? null : `${decimal}%`;
}

/**
 * Formats a lossless base-10 minor-unit integer string using BigInt arithmetic
 * so arbitrarily large totals never lose precision through IEEE-754 doubles.
 *
 * Returns `null` when the amount, currency, or minor-unit exponent is missing
 * or invalid.
 */
export function formatMinorAmount(
  amountMinor: string | null,
  currency: string | null,
  exponent: number | null,
  locale: string,
): string | null {
  const decimal = formatMinorDecimalShift(amountMinor, exponent);
  if (decimal === null || currency === null || exponent === null ||
    !CURRENCY_CODE_RE.test(currency) || !KNOWN_CURRENCIES.has(currency)) {
    return null;
  }

  const isNegative = decimal.startsWith('-');
  const [wholePart, fracPart] = decimal.replace(/^-/, '').split('.');

  const integerFormatter = new Intl.NumberFormat(locale, {
    useGrouping: true,
    maximumFractionDigits: 0,
  });

  // Format the integer part via BigInt-safe Intl.NumberFormat.format (supported in ES2020+/Node 16+/modern browsers)
  // falling back to manual grouping only if an older runtime rejects bigint.
  let formattedWhole: string;
  try {
    formattedWhole = integerFormatter.format(BigInt(wholePart));
  } catch {
    formattedWhole = wholePart;
  }

  const currencyParts = new Intl.NumberFormat(locale, {
    style: 'currency',
    currency,
    minimumFractionDigits: exponent,
    maximumFractionDigits: exponent,
  }).formatToParts(isNegative ? -1 : 1);

  const output: string[] = [];
  let wroteInteger = false;

  for (const part of currencyParts) {
    if (part.type === 'integer') {
      if (!wroteInteger) {
        output.push(formattedWhole);
        wroteInteger = true;
      }
      continue;
    }
    if (part.type === 'group') {
      // Grouping is already embedded in formattedWhole.
      continue;
    }
    if (part.type === 'fraction') {
      if (exponent > 0) {
        output.push(fracPart);
      }
      continue;
    }
    output.push(part.value);
  }

  return output.join('');
}

function toUtcDateString(utcMidnightMs: number): string {
  return new Date(utcMidnightMs).toISOString().slice(0, 10);
}

function parseUtcDate(value: string): number | null {
  if (!ISO_DATE_RE.test(value)) {
    return null;
  }
  const [yearStr, monthStr, dayStr] = value.split('-');
  const year = Number(yearStr);
  const month = Number(monthStr);
  const day = Number(dayStr);
  const utcMs = Date.UTC(year, month - 1, day);
  if (!Number.isFinite(utcMs)) {
    return null;
  }
  const roundTrip = toUtcDateString(utcMs);
  return roundTrip === value ? utcMs : null;
}

/**
 * Default B6 summary range: latest 30 UTC calendar days including today,
 * expressed as a half-open interval `[todayUtc - 29d, tomorrowUtc)`.
 */
export function getDefaultUtcRange(now: Date = new Date()): {
  from: string;
  to_exclusive: string;
} {
  const todayUtcMs = Date.UTC(
    now.getUTCFullYear(),
    now.getUTCMonth(),
    now.getUTCDate(),
  );
  return {
    from: toUtcDateString(todayUtcMs - (DEFAULT_FINANCE_WINDOW_DAYS - 1) * MS_PER_DAY),
    to_exclusive: toUtcDateString(todayUtcMs + MS_PER_DAY),
  };
}

export function validateUtcRange(
  from: string,
  toExclusive: string,
): UtcRangeValidationResult {
  const fromTrimmed = from.trim();
  const toTrimmed = toExclusive.trim();

  if (fromTrimmed === '' && toTrimmed === '') {
    return 'valid';
  }
  if ((fromTrimmed === '') !== (toTrimmed === '')) {
    return 'paired_required';
  }

  const fromMs = parseUtcDate(fromTrimmed);
  const toMs = parseUtcDate(toTrimmed);
  if (fromMs === null || toMs === null) {
    return 'invalid_date';
  }
  if (toMs <= fromMs) {
    return 'order_invalid';
  }

  const diffDays = (toMs - fromMs) / MS_PER_DAY;
  if (diffDays > MAX_FINANCE_RANGE_DAYS) {
    return 'range_too_large';
  }

  return 'valid';
}

export function formatUtcTimestamp(value: string | null, locale: string): string | null {
  if (!value) {
    return null;
  }
  const parsed = new Date(value);
  if (Number.isNaN(parsed.getTime())) {
    return null;
  }
  return new Intl.DateTimeFormat(locale, {
    dateStyle: 'medium',
    timeStyle: 'short',
    timeZone: 'UTC',
  }).format(parsed);
}

export function generateIdempotencyKey(): string {
  if (typeof globalThis.crypto?.randomUUID === 'function') {
    return globalThis.crypto.randomUUID();
  }
  if (typeof globalThis.crypto?.getRandomValues === 'function') {
    const bytes = new Uint8Array(16);
    globalThis.crypto.getRandomValues(bytes);
    return Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('');
  }
  return `bsr-${Date.now()}-${Math.random().toString(16).slice(2, 14)}`;
}

export function hasDisallowedControlChars(value: string): boolean {
  return DISALLOWED_CONTROL_RE.test(value);
}

export function isSafeRelativeAppPath(value: unknown): value is string {
  return (
    typeof value === 'string' &&
    value.startsWith('/') &&
    !value.startsWith('//') &&
    !value.includes('\\')
  );
}

export function isSafeStripeRedirectUrl(value: string): boolean {
  try {
    const parsed = new URL(value);
    if (parsed.protocol === 'https:') {
      return true;
    }
    if (
      parsed.protocol === 'http:' &&
      (parsed.hostname === 'localhost' || parsed.hostname === '127.0.0.1')
    ) {
      return true;
    }
    return false;
  } catch {
    return false;
  }
}
