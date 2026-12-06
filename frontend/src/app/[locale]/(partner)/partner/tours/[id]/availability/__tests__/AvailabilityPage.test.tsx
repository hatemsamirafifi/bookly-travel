import { Suspense, act } from 'react';
import { render, screen, fireEvent, waitFor, within } from '@testing-library/react';
import { NextIntlClientProvider } from 'next-intl';
import AvailabilityPage from '../page';
import {
  cancelPartnerDeparture,
  createPartnerDeparture,
  generatePartnerDepartures,
  getPartnerAvailability,
  getPartnerDepartures,
  previewPartnerSchedule,
  setPartnerAvailability,
  updatePartnerDeparture,
} from '@/lib/api/partner';
import en from '../../../../../../../../../messages/en.json';
import es from '../../../../../../../../../messages/es.json';
import itMessages from '../../../../../../../../../messages/it.json';

jest.mock('next-intl', () => jest.requireActual('@/test-utils/catalogIntl'));
jest.mock('@/lib/api/partner', () => ({
  getPartnerAvailability: jest.fn(),
  getPartnerDepartures: jest.fn(),
  previewPartnerSchedule: jest.fn(),
  setPartnerAvailability: jest.fn(),
  createPartnerDeparture: jest.fn(),
  generatePartnerDepartures: jest.fn(),
  updatePartnerDeparture: jest.fn(),
  cancelPartnerDeparture: jest.fn(),
}));

const catalogs = { en, es, it: itMessages };
const schedule = en.partner.tours.schedule;
const date = '2090-06-15';
const departure = {
  id: 101,
  tour_id: 42,
  tour_option_id: 11,
  option_title: 'Colosseum Morning',
  starts_at: `${date}T07:00:00Z`,
  timezone: 'Europe/Rome',
  local_date: date,
  local_time: '09:00:00',
  booking_cutoff_hours: 2,
  status: 'active' as const,
};
function availability(enabled = false) {
  return { data: { availability_enabled: enabled, rules: [], exceptions: [] } };
}

async function renderAvailabilityPage(locale: keyof typeof catalogs = 'en') {
  const params = Promise.resolve({ id: '42' });
  await act(async () => {
    render(
      <NextIntlClientProvider locale={locale} messages={catalogs[locale]} timeZone="UTC">
        <Suspense fallback={<div>Loading...</div>}>
          <AvailabilityPage params={params} />
        </Suspense>
      </NextIntlClientProvider>
    );
  });
}

describe('Tour Dates & Schedule', () => {
  beforeEach(() => {
    jest.resetAllMocks();
    jest.mocked(getPartnerAvailability).mockResolvedValue(availability());
    jest.mocked(getPartnerDepartures).mockResolvedValue({
      data: [departure],
      meta: {
        total: 1, max_horizon_days: 180,
        options: [{ id: 11, title: 'Colosseum Morning', start_time: '09:00', group_size_max: 12 }],
      },
    });
  });

  it.each(['en', 'es', 'it'] as const)('renders the tour switch and all four schedule modes in %s', async (locale) => {
    await renderAvailabilityPage(locale);
    const t = catalogs[locale].partner.tours.schedule;
    expect(screen.getByRole('heading', { name: t.title })).toBeInTheDocument();
    expect(screen.getByRole('switch', { name: t.commercial })).toHaveAttribute('aria-checked', 'false');
    const modes = within(screen.getByRole('combobox', { name: t.mode }));
    for (const mode of [t.specific, t.date_range, t.entire_month, t.ongoing]) {
      expect(modes.getByRole('option', { name: mode })).toBeInTheDocument();
    }
    expect(screen.getByText(`${date} · 09:00 (Europe/Rome)`)).toBeInTheDocument();
  });

  it('changes the tour switch independently of offered dates', async () => {
    await renderAvailabilityPage();
    jest.mocked(getPartnerAvailability).mockResolvedValue(availability(true));
    const commercial = screen.getByRole('switch', { name: schedule.commercial });
    fireEvent.click(commercial);
    await waitFor(() => expect(commercial).toHaveAttribute('aria-checked', 'true'));
    expect(setPartnerAvailability).toHaveBeenCalledWith('42', true);
    expect(cancelPartnerDeparture).not.toHaveBeenCalled();
  });

  it('submits the cutoff edit without capacity', async () => {
    await renderAvailabilityPage();
    const row = within(screen.getByText(`${date} · 09:00 (Europe/Rome)`).closest('li')!);
    fireEvent.click(row.getByRole('button', { name: schedule.cutoff }));
    fireEvent.change(row.getByRole('spinbutton', { name: schedule.cutoff }), { target: { value: '6' } });
    fireEvent.click(row.getByRole('button', { name: schedule.save }));
    await waitFor(() => expect(updatePartnerDeparture).toHaveBeenCalledWith('42', 101, { booking_cutoff_hours: 6 }));
  });

  it('requires an explicit confirmation to withdraw an offered date', async () => {
    await renderAvailabilityPage();
    fireEvent.click(screen.getByRole('button', { name: schedule.withdraw }));
    const confirmation = within(screen.getByRole('alert'));
    expect(confirmation.getByText(schedule.withdrawNotice)).toBeInTheDocument();
    expect(cancelPartnerDeparture).not.toHaveBeenCalled();
    fireEvent.click(confirmation.getByRole('button', { name: schedule.withdraw }));
    await waitFor(() => expect(cancelPartnerDeparture).toHaveBeenCalledWith('42', 101, { confirm_booked_cancellation: true }));
    expect(setPartnerAvailability).not.toHaveBeenCalled();
  });

  it('generates a bounded month and previews and saves a specific date without capacity', async () => {
    await renderAvailabilityPage();
    fireEvent.click(screen.getByRole('button', { name: schedule.generate }));
    await waitFor(() => expect(generatePartnerDepartures).toHaveBeenCalledWith('42', expect.objectContaining({ timezone: 'Europe/Rome' })));
    await waitFor(() => expect(screen.getByRole('button', { name: schedule.save })).toBeEnabled());
    fireEvent.change(screen.getAllByLabelText(schedule.date)[0], { target: { value: date } });
    jest.mocked(previewPartnerSchedule).mockResolvedValue({
      data: [{ ...departure, calendar_days: 1 }],
      meta: { conflicts: [] },
    });
    fireEvent.click(screen.getByRole('button', { name: schedule.preview }));
    const preview = await screen.findByRole('region', { name: schedule.previewTitle });
    expect(preview).toHaveTextContent(`${date} · 09:00 (Europe/Rome)`);
    expect(previewPartnerSchedule).toHaveBeenCalledWith('42', {
      schedule_mode: 'specific', tour_option_id: 11, local_date: date, local_time: '09:00', timezone: 'Europe/Rome', booking_cutoff_hours: 2,
    });
    expect(createPartnerDeparture).not.toHaveBeenCalled();

    fireEvent.change(screen.getByLabelText(schedule.time), { target: { value: '09:30' } });
    expect(screen.queryByRole('region', { name: schedule.previewTitle })).not.toBeInTheDocument();
    fireEvent.click(screen.getByRole('button', { name: schedule.save }));
    await waitFor(() => expect(createPartnerDeparture).toHaveBeenCalledWith('42', {
      tour_option_id: 11, local_date: date, local_time: '09:30', timezone: 'Europe/Rome', booking_cutoff_hours: 2,
    }));
  });
});
