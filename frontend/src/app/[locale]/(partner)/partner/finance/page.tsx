'use client';

import { Suspense } from 'react';
import { PartnerFinanceOverview } from '@/components/partner/finance/PartnerFinanceOverview';
import { PartnerAnalyticsSkeleton } from '@/components/partner/layout/PartnerSkeleton';

export default function PartnerFinancePage() {
  return (
    <Suspense fallback={<PartnerAnalyticsSkeleton />}>
      <PartnerFinanceOverview />
    </Suspense>
  );
}
