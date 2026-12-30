import en from '../../../../../messages/en.json';
import es from '../../../../../messages/es.json';
import it from '../../../../../messages/it.json';

function leafKeys(messages: object, prefix = ''): string[] {
  return Object.entries(messages).flatMap(([key, value]) => {
    const path = prefix ? `${prefix}.${key}` : key;
    if (typeof value === 'object' && value !== null && !Array.isArray(value)) return leafKeys(value, path);
    expect({ key: path, value }).toEqual({ key: path, value: expect.stringMatching(/\S/) });
    return [path];
  }).sort();
}

test.each([['es', es], ['it', it]])('%s has the same nonempty partner finance message keys as en', (_, messages) => {
  expect(leafKeys(messages.partner.finance)).toEqual(leafKeys(en.partner.finance));
});
