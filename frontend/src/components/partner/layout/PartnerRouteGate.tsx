'use client';

import { usePathname } from 'next/navigation';
import { useAuth } from '@/lib/hooks/useAuth';
import {
  isPartnerRouteAllowed,
  resolvePartnerNavigation,
} from '@/lib/partner-team/capabilities';
import { TeamAccessDenied } from '@/components/partner/team/TeamAccessDenied';

interface PartnerRouteGateProps {
  children: React.ReactNode;
}

export function PartnerRouteGate({ children }: PartnerRouteGateProps) {
  const pathname = usePathname() || '/partner';
  const { user } = useAuth();
  const navigation = resolvePartnerNavigation(user?.partnerTeam);

  if (!isPartnerRouteAllowed(pathname, navigation)) {
    return <TeamAccessDenied statusCode={403} />;
  }

  return <>{children}</>;
}
