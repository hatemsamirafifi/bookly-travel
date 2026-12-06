'use client';

import { useTranslations } from 'next-intl';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import type { BookingStatus } from '@/types/partner';

export interface BookingFilterValues {
  status?: BookingStatus;
  date_from?: string;
  date_to?: string;
  tour_id?: string;
  search?: string;
}

interface BookingFiltersProps {
  filters: BookingFilterValues;
  onFiltersChange: (filters: BookingFilterValues) => void;
  onApply: () => void;
  onClear: () => void;
  tours: { id: number; title: string }[];
}

const statuses: BookingStatus[] = [
  'confirmed', 'completed', 'cancellation_requested', 'cancelled', 'pending_payment', 'expired', 'no_show',
];

const selectClass = 'h-10 w-full rounded-md border border-gray-300 bg-white px-3 text-sm focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#0A2540]';

export function BookingFilters({ filters, onFiltersChange, onApply, onClear, tours }: BookingFiltersProps) {
  const t = useTranslations('partner.bookings');
  const change = <K extends keyof BookingFilterValues>(key: K, value: BookingFilterValues[K]) => {
    onFiltersChange({ ...filters, [key]: value || undefined });
  };

  return (
    <form
      className="space-y-4 rounded-xl border border-gray-200 bg-white p-4"
      onSubmit={(event) => { event.preventDefault(); onApply(); }}
    >
      <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-5">
        <label className="space-y-1 text-sm font-medium">
          <span>{t('filters.search')}</span>
          <Input type="search" value={filters.search ?? ''} maxLength={100} onChange={(e) => change('search', e.target.value)} />
        </label>
        <label className="space-y-1 text-sm font-medium">
          <span>{t('detail.tour')}</span>
          <select className={selectClass} value={filters.tour_id ?? ''} onChange={(e) => change('tour_id', e.target.value)}>
            <option value="">{t('filters.allTours')}</option>
            {tours.map((tour) => <option key={tour.id} value={tour.id}>{tour.title}</option>)}
          </select>
        </label>
        <label className="space-y-1 text-sm font-medium">
          <span>{t('detail.status')}</span>
          <select className={selectClass} value={filters.status ?? ''} onChange={(e) => change('status', e.target.value as BookingStatus)}>
            <option value="">{t('filters.allStatuses')}</option>
            {statuses.map((status) => <option key={status} value={status}>{t(`status.${status}`)}</option>)}
          </select>
        </label>
        <label className="space-y-1 text-sm font-medium">
          <span>{t('filters.from')}</span>
          <Input type="date" value={filters.date_from ?? ''} max={filters.date_to} onChange={(e) => change('date_from', e.target.value)} />
        </label>
        <label className="space-y-1 text-sm font-medium">
          <span>{t('filters.to')}</span>
          <Input type="date" value={filters.date_to ?? ''} min={filters.date_from} onChange={(e) => change('date_to', e.target.value)} />
        </label>
      </div>
      <div className="flex flex-wrap gap-2">
        <Button type="submit">{t('filters.apply')}</Button>
        <Button type="button" variant="outline" onClick={onClear}>{t('filters.clear')}</Button>
      </div>
    </form>
  );
}
