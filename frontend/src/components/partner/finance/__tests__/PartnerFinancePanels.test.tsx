import { fireEvent, screen, waitFor, within } from '@testing-library/react';
import * as financeApi from '@/lib/api/partner-finance';
import {
  bookingsFixture, commissionFixture, disputeFixture, earningsFixture, financePage, payoutFixture,
  previousStatementFixture, previousStatementNumber, statementDetailFixture, statementNumber,
  statementsFixture, transferFixture,
} from '../../../../../tests/fixtures/partner-finance';
import { PartnerCommissionTermsPanel } from '../PartnerCommissionTermsPanel';
import { PartnerEarningsPanel } from '../PartnerEarningsPanel';
import { PartnerFinanceBookingsPanel } from '../PartnerFinanceBookingsPanel';
import { PartnerSettlementsPanel } from '../PartnerSettlementsPanel';
import { PartnerStatementsPanel } from '../PartnerStatementsPanel';
import { mockFinanceHistory, renderFinance, testTranslations, useTestSearchParams } from '../../../../../tests/fixtures/partner-finance-test-utils';

jest.mock('next-intl', () => ({
  useLocale: () => 'en',
  useTranslations: (...args: Parameters<typeof testTranslations>) => testTranslations(...args),
}));
jest.mock('next/navigation', () => ({ useSearchParams: () => useTestSearchParams() }));
jest.mock('@/lib/hooks/useAuth', () => ({ useAuth: () => ({ user: { id: 10 }, sessionVersion: 1 }) }));
jest.mock('@/lib/api/partner-finance', () => ({
  __esModule: true,
  ...jest.requireActual('@/lib/api/partner-finance'),
  getPartnerSettlementTransfers: jest.fn(),
  getPartnerSettlementPayouts: jest.fn(),
  getPartnerSettlementDisputes: jest.fn(),
}));

const copy = testTranslations('partner.finance.phaseF');

beforeEach(() => { mockFinanceHistory('/en/partner/finance?tab=statements'); });
afterEach(() => {
  jest.restoreAllMocks();
  localStorage.clear();
});

test('earnings show separate currencies, visibility-only obligations and append-only ledger pagination', async () => {
  const read = jest.spyOn(financeApi, 'getPartnerFinanceEarnings').mockImplementation(async ({ page = 1 } = {}) => ({
    data: { ...earningsFixture.data, entries: earningsFixture.data.entries.map((row) => ({ ...row, id: page === 1 ? 1042 : 1043 })) },
    meta: { ...earningsFixture.meta, page, total: 26 },
  }));
  renderFinance(<PartnerEarningsPanel />);
  expect(await screen.findByText('€9,007,199,254,740,993.99')).toBeVisible();
  expect(screen.getAllByText('¥1,500')).toHaveLength(2);
  const unknownCurrency = within(screen.getByRole('heading', { name: 'ZZZ' }).closest('article')!);
  expect(unknownCurrency.getAllByText(copy('unavailable'))).toHaveLength(9);
  expect(screen.getAllByText(copy('platformNote'))).toHaveLength(3);
  expect(screen.getByText(copy('transferNotice'))).toBeVisible();
  fireEvent.click(screen.getByRole('button', { name: copy('next') }));
  expect(await screen.findByRole('rowheader', { name: '1043' })).toBeVisible();
  expect(read).toHaveBeenLastCalledWith({ page: 2 }, expect.any(AbortSignal));
});

test('finance bookings search by reference prefix with UTC and settlement filters, never render traveler fields', async () => {
  const booking = { ...bookingsFixture.data[0], traveler_name: 'Private Traveler', traveler_email: 'private@example.test', messages: ['Private pickup message'] };
  const read = jest.spyOn(financeApi, 'getPartnerFinanceBookings').mockResolvedValue({
    ...bookingsFixture, data: [booking],
  });
  renderFinance(<PartnerFinanceBookingsPanel />);
  expect(await screen.findByRole('rowheader', { name: 'BKO-8K2M9Q' })).toBeVisible();
  expect(screen.getByText(copy('zeroPiiNotice'))).toBeVisible();
  expect(screen.queryByText(/Private Traveler|private@example\.test|Private pickup message/)).not.toBeInTheDocument();
  expect(screen.getByText('15.55%')).toBeVisible();
  fireEvent.change(screen.getByRole('searchbox'), { target: { value: 'BKO-8' } });
  fireEvent.change(screen.getByLabelText('From (UTC, inclusive)'), { target: { value: '2026-12-01' } });
  fireEvent.change(screen.getByLabelText('To (UTC, exclusive)'), { target: { value: '2027-01-01' } });
  fireEvent.change(screen.getByRole('textbox', { name: copy('currency') }), { target: { value: 'eur' } });
  fireEvent.change(screen.getByLabelText(copy('channel')), { target: { value: 'stripe_destination_charge' } });
  fireEvent.change(screen.getByLabelText(copy('labels.reconciliation_status')), { target: { value: 'reconciled' } });
  fireEvent.click(screen.getByRole('button', { name: copy('apply') }));
  await waitFor(() => expect(read).toHaveBeenLastCalledWith({
    page: 1, search: 'BKO-8', from: '2026-12-01', to_exclusive: '2027-01-01', currency: 'EUR',
    settlement_channel: 'stripe_destination_charge', reconciliation_status: 'reconciled',
  }, expect.any(AbortSignal)));
  await screen.findByRole('rowheader', { name: 'BKO-8K2M9Q' });
});

test('commission terms show precedence, percentages and the read-only, non-ranking disclosure', async () => {
  jest.spyOn(financeApi, 'getPartnerCommissionTerms').mockResolvedValue(commissionFixture);
  renderFinance(<PartnerCommissionTermsPanel />);
  const ladder = await screen.findByRole('list');
  expect(within(ladder).getAllByRole('listitem').map((li) => li.textContent?.slice(1))).toEqual(
    commissionFixture.data.precedence_order.map((scope) => copy(`labels.${scope}`)),
  );
  expect(screen.getAllByText('15.55%')).toHaveLength(2);
  expect(screen.getByText(/read-only.*no effect on organic search ranking/i)).toBeVisible();
  expect(screen.queryByRole('button')).not.toBeInTheDocument();
});

test('settlements separate Connect transfers, bank payouts and disputes with their own records', async () => {
  jest.mocked(financeApi.getPartnerSettlementTransfers).mockResolvedValue({ data: [transferFixture], meta: financePage });
  jest.mocked(financeApi.getPartnerSettlementPayouts).mockResolvedValue({
    data: [payoutFixture, { ...payoutFixture, status: 'failed', provider_id: 'po_failed', failure_code: 'bank_declined', failure_message: 'Bank declined the payout' }],
    meta: { ...financePage, total: 2 },
  });
  jest.mocked(financeApi.getPartnerSettlementDisputes).mockResolvedValue({ data: [disputeFixture], meta: financePage });
  renderFinance(<PartnerSettlementsPanel />);
  expect(await screen.findByText('tr_example')).toBeVisible();
  expect(screen.getByText(copy('transferNotice'))).toBeVisible();
  expect(screen.getByText(copy('labels.transferred_to_connect'))).toBeVisible();
  expect(screen.queryByText('po_example')).not.toBeInTheDocument();
  fireEvent.keyDown(screen.getByRole('tab', { name: copy('settlementTabs.transfers') }), { key: 'ArrowRight' });
  expect(await screen.findByText('po_example')).toBeVisible();
  expect(screen.getByText(copy('labels.settled_bank_payout'))).toBeVisible();
  expect(screen.getByText('bank_declined')).toBeVisible();
  expect(screen.getByText('Bank declined the payout')).toBeVisible();
  expect(screen.queryByText(copy('transferNotice'))).not.toBeInTheDocument();
  fireEvent.click(screen.getByRole('tab', { name: copy('settlementTabs.disputes') }));
  expect(await screen.findByText('dp_example')).toBeVisible();
  expect(screen.getByText('€20.00')).toBeVisible();
  expect(screen.getByRole('columnheader', { name: copy('evidenceDue') })).toBeVisible();
  expect(screen.queryByText('po_example')).not.toBeInTheDocument();
});

async function openStatement() {
  jest.spyOn(financeApi, 'getPartnerSettlementStatements').mockResolvedValue(statementsFixture);
  jest.spyOn(financeApi, 'getPartnerSettlementStatementDetail').mockImplementation(async (number) =>
    number === previousStatementNumber ? previousStatementFixture : statementDetailFixture,
  );
  renderFinance(<PartnerStatementsPanel />);
  fireEvent.click(await screen.findByRole('link', { name: statementNumber }));
  await screen.findByRole('table', { name: copy('lines') });
}

test('statements show non-fiscal classification and follow version links in the detail panel', async () => {
  await openStatement();
  expect(screen.getByText(copy('nonFiscalNotice'))).toBeVisible();
  expect(screen.getByText(statementDetailFixture.data.content_sha256!)).toBeVisible();
  expect(screen.getByText('Version 2')).toBeVisible();
  fireEvent.click(screen.getByRole('link', { name: previousStatementNumber }));
  expect(await screen.findByText('Version 1')).toBeVisible();
  expect(screen.getByRole('link', { name: statementNumber })).toBeVisible();
  expect(screen.queryByRole('button', { name: /xlsx/i })).not.toBeInTheDocument();
});

test.each(['pdf', 'csv'] as const)('downloads a governed %s with bearer auth and no caching', async (format) => {
  const originalFetch = global.fetch;
  const blob = new Blob(['fixture']);
  const contentType = format === 'pdf' ? 'application/pdf' : 'text/csv; charset=UTF-8';
  const classification = 'settlement_statement_non_fiscal';
  const fetchMock = jest.fn().mockResolvedValue({
    ok: true,
    headers: new Headers({
      'Content-Disposition': `attachment; filename="statement.${format}"`,
      'Content-Type': contentType,
      'X-Document-Classification': classification,
    }),
    blob: async () => blob,
  });
  global.fetch = fetchMock;
  const originalCreate = URL.createObjectURL;
  const originalRevoke = URL.revokeObjectURL;
  URL.createObjectURL = jest.fn(() => 'blob:fixture');
  URL.revokeObjectURL = jest.fn();
  jest.useFakeTimers();
  try {
    localStorage.setItem('auth_token', 'finance-test-token');
    let filename = '';
    jest.spyOn(HTMLAnchorElement.prototype, 'click').mockImplementation(function (this: HTMLAnchorElement) {
      filename = this.download;
    });
    const download = jest.spyOn(financeApi, 'downloadPartnerSettlementStatement');
    await openStatement();
    fireEvent.click(screen.getByRole('button', { name: format === 'pdf' ? copy('downloadPdf') : copy('downloadCsv') }));
    await waitFor(() => expect(filename).toBe(`statement.${format}`));
    await expect(download.mock.results[0].value).resolves.toEqual({ blob, filename, contentType, classification });
    expect(fetchMock).toHaveBeenCalledWith(expect.stringContaining(`/statements/${statementNumber}/download?format=${format}&locale=en`), expect.objectContaining({
      cache: 'no-store', headers: expect.objectContaining({ Authorization: 'Bearer finance-test-token' }),
    }));
    jest.runOnlyPendingTimers();
  } finally {
    jest.useRealTimers();
    global.fetch = originalFetch;
    URL.createObjectURL = originalCreate;
    URL.revokeObjectURL = originalRevoke;
  }
});

test.each([
  [422, 'UNSUPPORTED_EXPORT_FORMAT'], [422, 'STATEMENT_NOT_FISCAL_INVOICE'], [503, 'AUDIT_LOG_UNAVAILABLE'],
])('localizes a %i governed download failure (%s)', async (status, errorCode) => {
  const originalFetch = global.fetch;
  global.fetch = jest.fn().mockResolvedValue({
    ok: false, status, json: async () => ({ message: 'Internal server text', error_code: errorCode }),
  });
  try {
    const download = jest.spyOn(financeApi, 'downloadPartnerSettlementStatement');
    await openStatement();
    fireEvent.click(screen.getByRole('button', { name: copy('downloadPdf') }));
    expect(await screen.findByRole('alert')).toHaveTextContent(copy(`downloadErrors.${errorCode}`));
    await expect(download.mock.results[0].value).rejects.toMatchObject({ status, errorCode, message: 'Internal server text' });
  } finally {
    global.fetch = originalFetch;
  }
});
