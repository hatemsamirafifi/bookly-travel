'use client';

import { useState, useRef } from 'react';
import { useRouter } from 'next/navigation';
import { useTranslations } from 'next-intl';
import { Bell } from 'lucide-react';
import { usePartnerRealtime } from '@/lib/hooks/usePartnerRealtime';
import { markNotificationAsRead, markAllNotificationsAsRead } from '@/lib/api/partner';
import { useFocusTrap } from '@/lib/hooks/useFocusTrap';
import { isSafeRelativeAppPath } from '@/lib/partner-finance/money';

export function NotificationBell() {
  const t = useTranslations('partner.notifications');
  const router = useRouter();
  const { notifications, unreadCount, refresh } = usePartnerRealtime();
  const [dropdownOpen, setDropdownOpen] = useState(false);
  const dropdownRef = useRef<HTMLDivElement>(null);

  useFocusTrap(dropdownRef, dropdownOpen);

  const handleMarkRead = async (id: string | number, actionUrl?: unknown) => {
    await markNotificationAsRead(String(id));
    refresh();
    if (isSafeRelativeAppPath(actionUrl)) {
      setDropdownOpen(false);
      router.push(actionUrl);
    }
  };

  const handleMarkAllRead = async () => {
    await markAllNotificationsAsRead();
    refresh();
  };

  return (
    <div className="relative">
      <button
        type="button"
        className="relative p-2 rounded-lg text-gray-600 hover:bg-gray-100 transition-colors"
        onClick={() => setDropdownOpen((v) => !v)}
        aria-label={`${t('title')}${unreadCount > 0 ? `, ${unreadCount} unread` : ''}`}
      >
        <Bell className="w-5 h-5" aria-hidden="true" />
        {unreadCount > 0 && (
          <span className="absolute top-1 right-1 flex h-4 w-4 items-center justify-center rounded-full bg-red-500 text-[10px] font-bold text-white ring-2 ring-white">
            {unreadCount > 9 ? '9+' : unreadCount}
          </span>
        )}
      </button>

      {dropdownOpen && (
        <>
          <div
            className="fixed inset-0 z-10"
            onClick={() => setDropdownOpen(false)}
            aria-hidden="true"
          />
          <div 
            ref={dropdownRef}
            className="absolute right-0 mt-2 w-80 bg-white rounded-xl shadow-lg border border-gray-200 z-20 overflow-hidden"
            role="dialog"
            aria-modal="true"
          >
            <div className="px-4 py-3 border-b border-gray-100 flex items-center justify-between">
              <h3 className="text-sm font-semibold text-gray-900">{t('title')}</h3>
              {unreadCount > 0 && (
                <button
                  type="button"
                  className="text-xs text-[#0A2540] hover:underline"
                  onClick={handleMarkAllRead}
                >
                  {t('markAllRead')}
                </button>
              )}
            </div>
            <div className="max-h-80 overflow-y-auto">
              {notifications.length === 0 ? (
                <div className="px-4 py-8 text-center text-sm text-gray-500">
                  {t('noNotifications')}
                </div>
              ) : (
                notifications.map((n) => (
                  <button
                    key={n.id}
                    type="button"
                    className="block w-full px-4 py-3 text-left border-b border-gray-50 hover:bg-gray-50 cursor-pointer focus-visible:outline-2 focus-visible:outline-focus"
                    onClick={() => handleMarkRead(n.id, n.data?.action_url)}
                  >
                    <p className="text-sm font-medium text-gray-900">{n.title}</p>
                    <p className="text-xs text-gray-500 mt-0.5 line-clamp-2">{n.body ?? n.message}</p>
                  </button>
                ))
              )}
            </div>
          </div>
        </>
      )}
    </div>
  );
}