import {
  formatBasisPoints,
  formatMinorDecimalShift,
  formatMinorAmount,
  getDefaultUtcRange,
  hasDisallowedControlChars,
  isSafeRelativeAppPath,
  isSafeStripeRedirectUrl,
  validateUtcRange,
} from '@/lib/partner-finance/money';

describe('exact decimal shifts', () => {
  it.each([
    ['0001500', 0, '1500'],
    ['-00050', 2, '-0.50'],
    ['-000', 3, '0.000'],
    ['0009', 3, '0.009'],
    ['900719925474099399123', 2, '9007199254740993991.23'],
  ])('shifts %s by %i decimal places', (minor, exponent, expected) => {
    expect(formatMinorDecimalShift(minor, exponent)).toBe(expected);
  });

  it('rejects unavailable, malformed or unsupported input', () => {
    expect(formatMinorDecimalShift(null, 2)).toBeNull();
    expect(formatMinorDecimalShift('1\n', 2)).toBeNull();
    expect(formatMinorDecimalShift('1.0', 2)).toBeNull();
    for (const exponent of [null, -1, 1.5, 10]) {
      expect(formatMinorDecimalShift('1', exponent)).toBeNull();
    }
    expect(formatMinorAmount('100', 'ZZZ', 2, 'en')).toBeNull();
  });

  it('formats basis points without rounding or converting integer strings', () => {
    expect(formatBasisPoints(1500)).toBe('15.00%');
    expect(formatBasisPoints('1555')).toBe('15.55%');
    expect(formatBasisPoints(0)).toBe('0.00%');
    expect(formatBasisPoints('900719925474099399')).toBe('9007199254740993.99%');
    expect(formatBasisPoints(Number.MAX_SAFE_INTEGER + 1)).toBeNull();
    expect(formatBasisPoints(undefined)).toBeNull();
    expect(formatBasisPoints(null)).toBeNull();
  });
});

describe('formatMinorAmount', () => {
  it('formats zero-, two-, and three-decimal currencies losslessly', () => {
    expect(formatMinorAmount('0', 'EUR', 2, 'en-US')).toBe('€0.00');
    expect(formatMinorAmount('10000', 'EUR', 2, 'en-US')).toBe('€100.00');
    expect(formatMinorAmount('2550', 'USD', 2, 'en-US')).toBe('$25.50');
    expect(formatMinorAmount('1500', 'JPY', 0, 'en-US')).toBe('¥1,500');
    expect(formatMinorAmount('12345', 'KWD', 3, 'en-US')).toMatch(/12\.345/);
    expect(formatMinorAmount('-350', 'EUR', 2, 'en-US')).toContain('3.50');
  });

  it('preserves full precision beyond Number.MAX_SAFE_INTEGER using BigInt', () => {
    const huge = '900719925474099399';
    const formatted = formatMinorAmount(huge, 'EUR', 2, 'en-US');
    expect(formatted).not.toBeNull();
    expect(formatted).toContain('9,007,199,254,740,993.99');
  });

  it('returns null for null, non-integer, negative exponent, or invalid currency inputs', () => {
    expect(formatMinorAmount(null, 'EUR', 2, 'en')).toBeNull();
    expect(formatMinorAmount('100', null, 2, 'en')).toBeNull();
    expect(formatMinorAmount('100', 'EUR', null, 'en')).toBeNull();
    expect(formatMinorAmount('100', 'EUR', -1, 'en')).toBeNull();
    expect(formatMinorAmount('100', 'eu', 2, 'en')).toBeNull();
    expect(formatMinorAmount('10.50', 'EUR', 2, 'en')).toBeNull();
    expect(formatMinorAmount('abc', 'EUR', 2, 'en')).toBeNull();
  });
});

describe('UTC range helpers', () => {
  it('builds a 30-day half-open UTC default interval including today', () => {
    const range = getDefaultUtcRange(new Date('2026-12-25T23:55:00Z'));
    expect(range).toEqual({
      from: '2026-11-26',
      to_exclusive: '2026-12-26',
    });
  });

  it('validates paired dates, calendar validity, order, and 366-day cap', () => {
    expect(validateUtcRange('', '')).toBe('valid');
    expect(validateUtcRange('2026-01-01', '')).toBe('paired_required');
    expect(validateUtcRange('', '2026-01-02')).toBe('paired_required');
    expect(validateUtcRange('2026-02-30', '2026-03-01')).toBe('invalid_date');
    expect(validateUtcRange('2026-01-10', '2026-01-10')).toBe('order_invalid');
    expect(validateUtcRange('2026-01-10', '2026-01-09')).toBe('order_invalid');
    expect(validateUtcRange('2025-01-01', '2026-01-02')).toBe('valid'); // 366 days
    expect(validateUtcRange('2025-01-01', '2026-01-03')).toBe('range_too_large'); // 367 days
  });
});

describe('safety helpers', () => {
  it('detects disallowed control chars while allowing newlines and tabs', () => {
    expect(hasDisallowedControlChars("Line 1\nLine 2\tOK")).toBe(false);
    expect(hasDisallowedControlChars('bad\x07bell')).toBe(true);
    expect(hasDisallowedControlChars('bad\x00null')).toBe(true);
  });

  it('accepts only safe relative paths and https/localhost Stripe redirects', () => {
    expect(isSafeRelativeAppPath('/en/partner/bookings/BK-123?support_request=BSR-1')).toBe(true);
    expect(isSafeRelativeAppPath('//evil.test')).toBe(false);
    expect(isSafeRelativeAppPath('https://evil.test')).toBe(false);
    expect(isSafeStripeRedirectUrl('https://connect.stripe.com/setup/e/acct_1')).toBe(true);
    expect(isSafeStripeRedirectUrl('http://localhost:8080/return')).toBe(true);
    expect(isSafeStripeRedirectUrl('javascript:alert(1)')).toBe(false);
    expect(isSafeStripeRedirectUrl('http://example.com/return')).toBe(false);
  });
});
