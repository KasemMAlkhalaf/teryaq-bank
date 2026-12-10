import { strict as assert } from 'node:assert';
import { test } from 'node:test';

import { compactSyp, phone, poundsToMinor, syp } from './format.ts';

test('money shows whole pounds with separators', () => {
  assert.equal(syp(189000000), '1,890,000 ل.س');
  assert.equal(syp(null), '—');
  assert.equal(compactSyp(150000000), '1.5M');
  assert.equal(compactSyp(2500000), '25K');
});

test('typed prices become minor units, Arabic digits included', () => {
  assert.equal(poundsToMinor('1,950,000'), 195000000);
  assert.equal(poundsToMinor('١٥٠٠'), 150000);
  assert.equal(poundsToMinor(''), null);
});

test('phones read the Syrian way', () => {
  assert.equal(phone('+963933123456'), '0933 123 456');
});
