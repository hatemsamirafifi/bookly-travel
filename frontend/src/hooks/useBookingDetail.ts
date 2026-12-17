'use client';

import { useQuery } from '@tanstack/react-query';
import { useAuth } from '@/lib/hooks/useAuth';
import { getBookingDetail } from '@/lib/api/my-bookings';

export function useBookingDetail(reference: string) {
  const { user } = useAuth();
  return useQuery({
    queryKey: ['bookingDetail', reference, user?.id],
    queryFn: async () => {
      const res = await getBookingDetail(reference);
      return res.data;
    },
    gcTime: 0,
    retry: 1,
    enabled: Boolean(reference),
  });
}
