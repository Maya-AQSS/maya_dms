import { act, renderHook, waitFor } from '@testing-library/react';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { ApiHttpError } from '../../../api/http';
import { deleteTheme, fetchThemes } from '../../../api/themes';
import { useThemes } from './useThemes';

vi.mock('../../../api/themes');
vi.mock('react-i18next', () => {
  const t = (key: string) => key;
  return { useTranslation: () => ({ t }) };
});

describe('useThemes.deleteTheme', () => {
  beforeEach(() => {
    vi.mocked(fetchThemes).mockResolvedValue({ data: [], meta: { current_page: 1, per_page: 15, total: 0, last_page: 1 } });
  });

  it.each([
    [409, 'errors.errorInUse'],
    [403, 'errors.errorForbidden'],
  ])('un %i se explica con %s', async (status, message) => {
    vi.mocked(deleteTheme).mockRejectedValue(new ApiHttpError('x', status));
    const { result } = renderHook(() => useThemes());
    await waitFor(() => expect(result.current.loading).toBe(false));

    await act(async () => {
      await expect(result.current.deleteTheme('t1')).rejects.toThrow();
    });

    expect(result.current.actionError).toBe(message);
  });
});
