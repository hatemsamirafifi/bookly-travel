import enMessages from '../../../../../messages/en.json';
import esMessages from '../../../../../messages/es.json';
import itMessages from '../../../../../messages/it.json';

function collectLeafKeys(obj: Record<string, unknown>, prefix = ''): string[] {
  const keys: string[] = [];
  for (const [k, v] of Object.entries(obj)) {
    const full = prefix ? `${prefix}.${k}` : k;
    if (v !== null && typeof v === 'object' && !Array.isArray(v)) {
      keys.push(...collectLeafKeys(v as Record<string, unknown>, full));
    } else {
      keys.push(full);
    }
  }
  return keys.sort();
}

describe('E1-T07 partner team i18n parity', () => {
  it('maintains 100% key parity across en, es, and it for partner.team and teamInvite', () => {
    const enTeamKeys = collectLeafKeys(enMessages.partner.team as unknown as Record<string, unknown>, 'partner.team');
    const esTeamKeys = collectLeafKeys(esMessages.partner.team as unknown as Record<string, unknown>, 'partner.team');
    const itTeamKeys = collectLeafKeys(itMessages.partner.team as unknown as Record<string, unknown>, 'partner.team');

    expect(esTeamKeys).toEqual(enTeamKeys);
    expect(itTeamKeys).toEqual(enTeamKeys);

    const enInviteKeys = collectLeafKeys(enMessages.teamInvite as unknown as Record<string, unknown>, 'teamInvite');
    const esInviteKeys = collectLeafKeys(esMessages.teamInvite as unknown as Record<string, unknown>, 'teamInvite');
    const itInviteKeys = collectLeafKeys(itMessages.teamInvite as unknown as Record<string, unknown>, 'teamInvite');

    expect(esInviteKeys).toEqual(enInviteKeys);
    expect(itInviteKeys).toEqual(enInviteKeys);

    expect(typeof enMessages.partner.nav.team).toBe('string');
    expect(typeof esMessages.partner.nav.team).toBe('string');
    expect(typeof itMessages.partner.nav.team).toBe('string');
  });

  it('maintains full leaf-key parity across all message files', () => {
    const enAll = collectLeafKeys(enMessages as unknown as Record<string, unknown>);
    const esAll = collectLeafKeys(esMessages as unknown as Record<string, unknown>);
    const itAll = collectLeafKeys(itMessages as unknown as Record<string, unknown>);

    expect(esAll).toEqual(enAll);
    expect(itAll).toEqual(enAll);
  });
});
