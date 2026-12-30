'use client';

import { Suspense } from 'react';
import { PartnerFinanceHub } from '@/components/partner/finance/PartnerFinanceHub';
import { PartnerAnalyticsSkeleton } from '@/components/partner/layout/PartnerSkeleton';

export default function PartnerFinancePage() {
  return (
    <Suspense fallback={<PartnerAnalyticsSkeleton />}>
      <PartnerFinanceHub />
    </Suspense>
  );
}
