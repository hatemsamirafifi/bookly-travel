import { useId, type KeyboardEvent, type ReactNode } from 'react';

type FinanceTab<T extends string> = { id: T; label: string; content: () => ReactNode };

export function FinanceTabs<T extends string>({ tabs, label, selected, onSelect }: {
  tabs: readonly FinanceTab<T>[];
  label: string;
  selected: T;
  onSelect: (tab: T) => void;
}) {
  const id = useId();
  const tabId = (tab: T) => `${id}-tab-${tab}`;
  const panelId = (tab: T) => `${id}-panel-${tab}`;

  function onKeyDown(event: KeyboardEvent<HTMLButtonElement>, index: number) {
    const last = tabs.length - 1;
    let next: number;
    switch (event.key) {
      case 'ArrowLeft': next = index === 0 ? last : index - 1; break;
      case 'ArrowRight': next = index === last ? 0 : index + 1; break;
      case 'Home': next = 0; break;
      case 'End': next = last; break;
      default: return;
    }
    event.preventDefault();
    const target = tabs[next].id;
    document.getElementById(tabId(target))?.focus();
    if (target !== selected) onSelect(target);
  }

  return (
    <>
      <div role="tablist" aria-label={label} className="flex min-w-0 flex-wrap gap-1.5 rounded-xl border border-border bg-surface p-2">
        {tabs.map(({ id: tab, label }, index) => (
          <button
            key={tab}
            id={tabId(tab)}
            type="button"
            role="tab"
            aria-selected={selected === tab}
            aria-controls={panelId(tab)}
            tabIndex={selected === tab ? 0 : -1}
            onKeyDown={(event) => onKeyDown(event, index)}
            onClick={() => { if (tab !== selected) onSelect(tab); }}
            className={`min-h-11 rounded-lg border px-3 py-2 text-sm font-semibold text-primary outline-offset-2 focus-visible:outline-2 focus-visible:outline-primary ${selected === tab ? 'border-primary bg-accent' : 'border-transparent hover:bg-surface-alt'}`}
          >
            {label}
          </button>
        ))}
      </div>
      {tabs.map(({ id: tab, content }) => (
        <div
          key={tab}
          id={panelId(tab)}
          role="tabpanel"
          aria-labelledby={tabId(tab)}
          hidden={tab !== selected}
          tabIndex={0}
          className="min-w-0 rounded-lg outline-offset-2 focus-visible:outline-2 focus-visible:outline-primary"
        >
          {tab === selected && content()}
        </div>
      ))}
    </>
  );
}
