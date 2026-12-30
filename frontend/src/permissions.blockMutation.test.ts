import { describe, expect, it } from 'vitest';
import { canMutateDocumentBlocks, canMutateTemplateBlocks } from './permissions';

const all = () => true;

describe('canMutateTemplateBlocks', () => {
  it.each([
    ['draft', true],
    ['rejected', true],
    ['in_review', false],
    ['published', false],
  ])('con la plantilla en %s, el autor puede cambiar los bloques: %s', (status, expected) => {
    expect(canMutateTemplateBlocks(all, 'autor', { created_by: 'autor', status })).toBe(expected);
  });
});

describe('canMutateDocumentBlocks', () => {
  it.each([
    ['edit', true],
    ['read', false],
    [null, true],
  ])('con un compartido «%s» y document.update: %s', (share_permission, expected) => {
    expect(canMutateDocumentBlocks(all, 'otro', { owner_id: 'titular', status: 'draft', share_permission })).toBe(expected);
  });
});
