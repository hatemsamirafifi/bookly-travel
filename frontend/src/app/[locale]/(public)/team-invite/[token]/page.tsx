import type { Metadata } from 'next';
import { TeamInvitationAcceptClient } from '@/components/partner/team/TeamInvitationAcceptClient';

export const metadata: Metadata = {
  robots: {
    index: false,
    follow: false,
  },
};

interface TeamInvitePageProps {
  params: Promise<{ locale: string; token: string }>;
}

export default async function TeamInvitePage({ params }: TeamInvitePageProps) {
  const { token } = await params;

  return <TeamInvitationAcceptClient token={token} />;
}
