import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { render } from '@testing-library/react';
import { useSyncExternalStore, type ReactNode } from 'react';
import messages from '../../messages/en.json';

export function testTranslations(namespace?: string) {
  const lookup = (key: string) => {
    const path = namespace ? `${namespace}.${key}` : key;
    let value: unknown = messages;
    for (const segment of path.split('.')) {
      if (!value || typeof value !== 'object') return undefined;
      value = (value as Record<string, unknown>)[segment];
    }
    return typeof value === 'string' ? value : undefined;
  };
  return Object.assign(
    (key: string, values?: Record<string, string | number>) => (lookup(key) ?? key)
      .replace(/\{(\w+)(?:, number)?\}/g, (match, name: string) => String(values?.[name] ?? match)),
    { has: (key: string) => lookup(key) !== undefined },
  );
}

function subscribe(callback: () => void) {
  window.addEventListener('popstate', callback);
  return () => window.removeEventListener('popstate', callback);
}

export function useTestSearchParams() {
  return new URLSearchParams(useSyncExternalStore(subscribe, () => window.location.search));
}

export function mockFinanceHistory(url: string) {
  window.history.replaceState(null, '', url);
  const pushState = window.history.pushState.bind(window.history);
  return jest.spyOn(window.history, 'pushState').mockImplementation((...args) => {
    pushState(...args);
    window.dispatchEvent(new PopStateEvent('popstate'));
  });
}

export function renderFinance(ui: ReactNode) {
  const client = new QueryClient({ defaultOptions: { queries: { retry: false } } });
  return render(<QueryClientProvider client={client}>{ui}</QueryClientProvider>);
}
