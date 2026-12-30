import type { ReactElement } from 'react';
import { render, screen, fireEvent, waitFor, act, cleanup } from '@testing-library/react';
import { describe, it, expect, vi, beforeAll, beforeEach } from 'vitest';
import i18n from '../../../../i18n';
import { WizardStep3Users } from '../WizardStep3Users';
import {
  searchTemplateReviewerCandidates,
  searchDocumentReviewerCandidates,
  fetchMe,
} from '../../../../api/users';
import { UserProfileProvider } from '../../../../features/user-profile';

vi.mock('../../../../api/users', () => ({
  searchTemplateReviewerCandidates: vi.fn().mockResolvedValue({ data: [{ id: 'u2', name: 'User 2', role: 'Staff' }] }),
  searchDocumentReviewerCandidates: vi.fn().mockResolvedValue({ data: [{ id: 'u2', name: 'User 2', role: 'Staff' }] }),
  fetchMe: vi.fn().mockResolvedValue({
    data: {
      id: 'usr_step3',
      email: null,
      name: null,
      study_type_ids: [],
      study_ids: [],
      module_ids: [],
      team_ids: [],
      permissions: ['template.show'],
      locale: 'es',
      source: 'fdw' as const,
    },
  }),
}));

// Mock dnd-kit for Step 3
vi.mock('@dnd-kit/core', () => ({
  DndContext: ({ children }: any) => <div>{children}</div>,
  closestCenter: vi.fn(),
  PointerSensor: vi.fn(),
  useSensor: vi.fn(),
  useSensors: vi.fn(() => []),
}));

vi.mock('@dnd-kit/sortable', () => ({
  SortableContext: ({ children }: any) => <div>{children}</div>,
  verticalListSortingStrategy: {},
  useSortable: () => ({
    attributes: {},
    listeners: {},
    setNodeRef: vi.fn(),
    transform: null,
    transition: null,
    isDragging: false,
  }),
}));

const mockValidators = [
  { userId: 'u1', name: 'User 1', role: 'Teacher' },
];

const mockSearchResults = [
  { id: 'u2', name: 'User 2', role: 'Staff' },
];

async function renderWithProfile(ui: ReactElement) {
  let renderResult: ReturnType<typeof render> | null = null;
  await act(async () => {
    renderResult = render(<UserProfileProvider>{ui}</UserProfileProvider>);
  });
  return renderResult!;
}

describe('WizardStep3Users', () => {
  // El componente resuelve el placeholder de búsqueda vía `t('documents:...')`.
  // Sin inicializar i18n, `t()` devuelve la clave y las queries por placeholder
  // fallan. jsdom expone `navigator.language = 'en-US'`, así que forzamos 'es'.
  beforeAll(async () => {
    await i18n.changeLanguage('es');
  });

  const defaultProps = {
    validators: mockValidators,
    onValidatorsChange: vi.fn(),
    validationType: 'libre' as const,
    onValidationTypeChange: vi.fn(),
    documentValidators: [],
    onDocumentValidatorsChange: vi.fn(),
    documentValidationType: 'libre' as const,
    onDocumentValidationTypeChange: vi.fn(),
  };

  beforeEach(() => {
    vi.clearAllMocks();
    vi.mocked(fetchMe).mockResolvedValue({
      data: {
        id: 'usr_step3',
        email: null,
        name: null,
        study_type_ids: [],
        study_ids: [],
        module_ids: [],
        team_ids: [],
        permissions: ['template.show'],
        locale: 'es',
        source: 'fdw',
      },
    });
    vi.mocked(searchTemplateReviewerCandidates).mockResolvedValue({ data: mockSearchResults });
    vi.mocked(searchDocumentReviewerCandidates).mockResolvedValue({ data: mockSearchResults });
  });

  it('renders validators correctly', async () => {
    await renderWithProfile(<WizardStep3Users {...defaultProps} />);
    expect(screen.getByText('User 1')).toBeTruthy();
  });

  it('switches between Libre and Ordenada', async () => {
    await renderWithProfile(<WizardStep3Users {...defaultProps} />);
    const orderedBtn = screen.getAllByRole('button', { name: 'Ordenada' })[0];
    fireEvent.click(orderedBtn);
    expect(defaultProps.onValidationTypeChange).toHaveBeenCalledWith('ordenada');
  });

  it('removes a validator after confirmation', async () => {
    await renderWithProfile(<WizardStep3Users {...defaultProps} />);
    const removeBtn = screen.getByText('✕');
    fireEvent.click(removeBtn);
    expect(screen.getByText(/¿Eliminar a/i)).toBeTruthy();
    const confirmBtn = screen.getByRole('button', { name: 'Eliminar definitivamente' });
    fireEvent.click(confirmBtn);
    expect(defaultProps.onValidatorsChange).toHaveBeenCalledWith([]);
  });

  it('no llama a la API de búsqueda sin permiso template.show', async () => {
    vi.mocked(fetchMe).mockResolvedValue({
      data: {
        id: 'usr_step3',
        email: null,
        name: null,
        study_type_ids: [],
        study_ids: [],
        module_ids: [],
        team_ids: [],
        permissions: [],
        locale: 'es',
        source: 'fdw',
      },
    });
    await renderWithProfile(<WizardStep3Users {...defaultProps} validators={[]} />);

    const searchInput = screen.getAllByPlaceholderText('Filtrar usuarios...')[0];
    expect(searchInput).toHaveProperty('disabled', true);
    expect(screen.getAllByText(/No tienes permiso para buscar usuarios/i).length).toBeGreaterThan(0);
    expect(searchTemplateReviewerCandidates).not.toHaveBeenCalled();
    expect(searchDocumentReviewerCandidates).not.toHaveBeenCalled();
  });

  it('searches and adds a new validator', async () => {
    await renderWithProfile(<WizardStep3Users {...defaultProps} validators={[]} />);

    await waitFor(() => {
      expect(vi.mocked(fetchMe)).toHaveBeenCalled();
    });

    const searchInputs = screen.getAllByPlaceholderText('Filtrar usuarios...');
    fireEvent.change(searchInputs[0], { target: { value: 'User 2' } });

    await waitFor(() => {
      expect(searchTemplateReviewerCandidates).toHaveBeenCalledWith('User 2');
      expect(screen.getAllByText('User 2').length).toBeGreaterThan(0);
    });

    fireEvent.click(screen.getAllByText('User 2')[0].closest('button')!);

    expect(defaultProps.onValidatorsChange).toHaveBeenCalledWith([
      { userId: 'u2', name: 'User 2', role: 'Staff' }
    ]);
  });

  describe('añadirse a uno mismo', () => {
    const asAuthor = (permissions: string[]) =>
      vi.mocked(fetchMe).mockResolvedValue({
        data: { id: 'usr_step3', email: null, name: 'Autora', permissions, locale: 'es' },
      });
    const labels = () =>
      screen.queryAllByRole('button', { name: /Añadirme como validador/ }).map((b) => b.getAttribute('aria-label'));

    it('se ofrece en una compartida sin validadores, en cada lista', async () => {
      asAuthor(['template.show', 'template.assign-review', 'template.review', 'document.review']);
      await renderWithProfile(<WizardStep3Users {...defaultProps} visibilityLevel="global" validators={[]} />);

      fireEvent.click(screen.getByRole('button', { name: 'Añadirme como validador: Validadores de la plantilla' }));
      fireEvent.click(screen.getByRole('button', { name: 'Añadirme como validador: Validadores del documento' }));

      const self = [expect.objectContaining({ userId: 'usr_step3', name: 'Autora' })];
      expect(defaultProps.onValidatorsChange).toHaveBeenCalledWith(self);
      expect(defaultProps.onDocumentValidatorsChange).toHaveBeenCalledWith(self);
    });

    it('solo mientras la lista está vacía', async () => {
      asAuthor(['template.show', 'template.assign-review', 'template.review', 'document.review']);
      await renderWithProfile(<WizardStep3Users {...defaultProps} visibilityLevel="global" />);

      expect(labels()).toEqual(['Añadirme como validador: Validadores del documento']);
    });

    it.each([
      ['template.review', 'Validadores de la plantilla'],
      ['document.review', 'Validadores del documento'],
    ])('con solo %s, en «%s»', async (permission, list) => {
      asAuthor(['template.show', 'template.assign-review', permission]);
      await renderWithProfile(<WizardStep3Users {...defaultProps} visibilityLevel="global" validators={[]} />);

      expect(labels()).toEqual([`Añadirme como validador: ${list}`]);
    });

    it('no en una personal, que no los necesita, ni sin permiso para asignarlos', async () => {
      asAuthor(['template.show', 'template.assign-review', 'template.review', 'document.review']);
      await renderWithProfile(<WizardStep3Users {...defaultProps} visibilityLevel="personal" validators={[]} />);
      expect(labels()).toEqual([]);
      cleanup();

      asAuthor(['template.show', 'template.review', 'document.review']);
      await renderWithProfile(<WizardStep3Users {...defaultProps} visibilityLevel="global" validators={[]} />);
      expect(labels()).toEqual([]);
    });
  });

  it('no excluye al creador: la búsqueda de candidatos no envía exclude_user_id', async () => {
    await renderWithProfile(<WizardStep3Users {...defaultProps} validators={[]} />);

    await waitFor(() => {
      expect(vi.mocked(fetchMe)).toHaveBeenCalled();
    });

    const searchInputs = screen.getAllByPlaceholderText('Filtrar usuarios...');
    fireEvent.change(searchInputs[0], { target: { value: 'ab' } });
    fireEvent.change(searchInputs[1], { target: { value: 'ab' } });

    await waitFor(() => {
      expect(searchTemplateReviewerCandidates).toHaveBeenCalledWith('ab');
      expect(searchDocumentReviewerCandidates).toHaveBeenCalledWith('ab');
    });
  });
});
