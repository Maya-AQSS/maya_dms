import { render, screen, fireEvent, waitFor, act } from '@testing-library/react';
import { describe, it, expect, vi, beforeAll, beforeEach } from 'vitest';
import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import i18n from '../../../../i18n';
import { TemplateWizard } from '../TemplateWizard';
import {
  createTemplate,
  updateTemplate,
  syncDocumentReviewers,
  syncTemplateValidators,
  submitTemplateForReview,
  publishTemplate,
} from '../../../../api/templates';
import { fetchBlocks } from '../../../../api/blocks';
import { fetchMe } from '../../../../api/users';
import { MemoryRouter } from 'react-router-dom';
import { UserProfileProvider } from '../../../../features/user-profile';

// --- Mocks ---

vi.mock('@ceedcv-maya/shared-editor-react', async (importOriginal) => {
  const actual = await importOriginal<typeof import('@ceedcv-maya/shared-editor-react')>();
  return {
    ...actual,
    MayaEditor: ({
      initialContent,
      onChange,
      placeholder,
    }: {
      initialContent?: string;
      onChange?: (html: string) => void;
      placeholder?: string;
    }) => (
      <textarea
        data-testid="changelog-editor"
        placeholder={placeholder}
        defaultValue={typeof initialContent === 'string' ? initialContent : ''}
        onChange={(e) => onChange?.(e.target.value)}
      />
    ),
  };
});

vi.mock('../../../../api/templates');
vi.mock('../../../../api/blocks');
vi.mock('../../../../api/users', () => ({
  fetchMe: vi.fn().mockResolvedValue({
    data: {
      id: 'usr_wizard_test',
      email: null,
      name: null,
      department: null,
      study_type_ids: [],
      study_ids: [],
      module_ids: [],
      team_ids: [],
      permissions: [
        'template.create',
        'template.index',
        'template.show',
        'block.index',
        'block.show',
        'block.create',
        'block.update',
        'block.delete',
      ],
      locale: 'es',
      source: 'fdw' as const,
    },
  }),
  searchTemplateReviewerCandidates: vi.fn().mockResolvedValue({ data: [] }),
  searchDocumentReviewerCandidates: vi.fn().mockResolvedValue({ data: [] }),
}));
vi.mock('../../../../features/hierarchy', () => ({
  useHierarchy: () => ({ hierarchy: [], teams: [], loading: false, error: null }),
  HierarchyProvider: ({ children }: { children: React.ReactNode }) => <>{children}</>,
}));

vi.mock('@ceedcv-maya/shared-ui-react', async (importOriginal) => {
  const actual = await importOriginal<typeof import('@ceedcv-maya/shared-ui-react')>();
  return {
    ...actual,
    DatePicker: ({
      value,
      onChange,
      ariaLabel,
      disabled,
    }: {
      value: string | null | undefined;
      onChange: (date: string | null) => void;
      ariaLabel?: string;
      disabled?: boolean;
    }) => (
      <input
        type="date"
        aria-label={ariaLabel}
        disabled={disabled}
        value={value ?? ''}
        onChange={(e) => onChange(e.target.value ? e.target.value : null)}
      />
    ),
  };
});

// Mock dnd-kit globally for the wizard
vi.mock('@dnd-kit/core', () => ({
  DndContext: ({ children }: any) => <div>{children}</div>,
  closestCenter: vi.fn(),
  PointerSensor: vi.fn(),
  KeyboardSensor: vi.fn(),
  useSensor: vi.fn(),
  useSensors: vi.fn(() => []),
}));

vi.mock('@dnd-kit/sortable', () => ({
  SortableContext: ({ children }: any) => <div>{children}</div>,
  verticalListSortingStrategy: {},
  sortableKeyboardCoordinates: vi.fn(),
  arrayMove: (arr: any) => arr,
  useSortable: () => ({
    attributes: {},
    listeners: {},
    setNodeRef: vi.fn(),
    transform: null,
    transition: null,
    isDragging: false,
  }),
}));

const mockNavigate = vi.fn();
vi.mock('react-router-dom', async () => {
  const actual = await vi.importActual<typeof import('react-router-dom')>('react-router-dom');
  return {
    ...actual,
    useNavigate: () => mockNavigate,
    useBlocker: () => ({
      state: 'unblocked',
      proceed: vi.fn(),
      reset: vi.fn(),
    }),
  };
});

describe('TemplateWizard Integration', () => {
  // El wizard resuelve títulos y placeholders vía `t('templates:...')`. Sin
  // inicializar i18n, `t()` devuelve la clave y las queries por texto fallan.
  // jsdom expone `navigator.language = 'en-US'`, así que forzamos 'es'.
  beforeAll(async () => {
    await i18n.changeLanguage('es');
  });

  const fullTemplate = (overrides: Partial<Record<string, unknown>> = {}) => ({
    id: 't1',
    name: 'Existing',
    description: null,
    visibility_level: 'personal',
    delivery_deadline: '2099-01-01T00:00:00Z',
    document_delivery_deadline: '2099-06-01T00:00:00Z',
    study_type_id: null,
    study_id: null,
    module_id: null,
    team_id: null,
    created_by: 'u1',
    status: 'draft',
    version: 1,
    review_stages: 1,
    review_mode: 'parallel',
    ...overrides,
  });

  beforeEach(() => {
    vi.clearAllMocks();
    (fetchBlocks as any).mockResolvedValue({ data: [] });
    (createTemplate as any).mockImplementation(async (payload: { name?: string }) =>
      fullTemplate({ id: 't123', name: payload.name ?? 'Existing' }),
    );
    (updateTemplate as any).mockImplementation(async (_id: string, payload: { name?: string }) =>
      fullTemplate({ name: payload.name ?? 'Existing' }),
    );
    (syncTemplateValidators as any).mockResolvedValue({ data: [] });
    (submitTemplateForReview as any).mockResolvedValue(
      fullTemplate({ status: 'published' }),
    );
    (publishTemplate as any).mockResolvedValue(
      fullTemplate({ status: 'published' }),
    );
  });

  const renderWizard = async (props = {}) => {
    let renderResult: ReturnType<typeof render> | null = null;
    const queryClient = new QueryClient({
      defaultOptions: { queries: { retry: false }, mutations: { retry: false } },
    });
    await act(async () => {
      renderResult = render(
        <QueryClientProvider client={queryClient}>
          <MemoryRouter>
            <UserProfileProvider>
              <TemplateWizard {...props} />
            </UserProfileProvider>
          </MemoryRouter>
        </QueryClientProvider>,
      );
    });
    return renderResult!;
  };

  it('completes full "Create" flow from Step 1 to Step 4', async () => {
    const mockNewTemplate = fullTemplate({ id: 't123', name: 'New Template' });
    (createTemplate as any).mockResolvedValue(mockNewTemplate);
    (fetchBlocks as any).mockResolvedValue({
      data: [{
        id: 'b1',
        title: 'Block 1',
        mandatory: true,
        block_state: 'editable',
        default_content: { text: 'content' },
      }],
    });

    await renderWizard({ processId: 'proc-test-1' });

    await waitFor(() => {
      expect(vi.mocked(fetchMe)).toHaveBeenCalled();
    });

    // Step 1: Properties
    expect(screen.getByText('Nueva plantilla')).toBeTruthy();
    
    const nameInput = screen.getAllByPlaceholderText(/Nombre de la plantilla/i)[0];
    fireEvent.change(nameInput, { target: { value: 'New Template' } });

    const deadlineInput = screen.getByLabelText(/Plazo de entrega/i);
    fireEvent.change(deadlineInput, { target: { value: '2099-01-01' } });

    const documentDeadlineInput = screen.getByLabelText(/Fecha límite de validación del documento/i);
    fireEvent.change(documentDeadlineInput, { target: { value: '2099-06-01' } });

    await waitFor(() => {
      expect((deadlineInput as HTMLInputElement).value).toBe('2099-01-01');
      expect((documentDeadlineInput as HTMLInputElement).value).toBe('2099-06-01');
    });

    const continueBtn = screen.getByRole('button', { name: /Guardar y continuar →/ });
    fireEvent.click(continueBtn);

    await waitFor(() => {
      expect(createTemplate).toHaveBeenCalled();
      expect(screen.getByRole('heading', { name: 'New Template' })).toBeTruthy();
      expect(screen.getByText(/Bloques \(/i)).toBeTruthy(); // Transitioned to Step 2
    }, { timeout: 10000 });

    // Step 2: Blocks
    // We already have 1 block from mocked fetchBlocks
    await waitFor(() => {
      const btn = screen.getByRole('button', { name: /Guardar y continuar →/ }) as HTMLButtonElement;
      expect(btn.disabled).toBe(false);
    }, { timeout: 10000 });
    fireEvent.click(screen.getByRole('button', { name: /Guardar y continuar →/ }));

    await waitFor(() => {
      expect(screen.getAllByText(/validadores.*\(0\)/i).length).toBeGreaterThan(0); // Paso 3
    }, { timeout: 10000 });

    // Step 3: Users
    fireEvent.click(screen.getByRole('button', { name: /Guardar y continuar →/ }));

    await waitFor(() => {
      expect(screen.getByText('Revisión final')).toBeTruthy(); // Transitioned to Step 4 (Resumen)
    }, { timeout: 10000 });

    // Step 4: Summary -> Finish (esperar a que la bandeja de bloques del resumen cargue; sin esto
    // «Publicar plantilla» sigue disabled por blocksLoading/blocksCount y el clic no navega).
    // Primero, el recuento del propio resumen: al entrar, el botón aún lleva el
    // blocksLoading/blocksCount del paso 2 (habilitado) hasta que el efecto del
    // resumen lo pone a cargando; comprobar solo `disabled` dejaba que el clic cayera
    // en ese hueco y se perdiera (fallo intermitente).
    await waitFor(() => {
      expect(screen.getByText('Plantilla — 1 bloque')).toBeTruthy();
    }, { timeout: 10000 });
    await waitFor(() => {
      const publishBtn = screen.getByRole('button', { name: /Publicar plantilla/ }) as HTMLButtonElement;
      expect(publishBtn.disabled).toBe(false);
    }, { timeout: 10000 });
    fireEvent.click(screen.getByRole('button', { name: /Publicar plantilla/ }));

    await waitFor(() => {
      expect(screen.getByTestId('changelog-editor')).toBeTruthy();
    }, { timeout: 10000 });

    fireEvent.change(screen.getByTestId('changelog-editor'), {
      target: { value: 'Primera publicación con changelog.' },
    });
    // Exact name: el modal de changelog expone «Publicar», distinto del
    // disparador «Publicar plantilla» que sigue en el DOM tras él.
    fireEvent.click(screen.getByRole('button', { name: 'Publicar' }));

    // Sin validadores, «Publicar plantilla» publica directamente
    // (POST /templates/{id}/publish), no envía a validación.
    await waitFor(() => {
      expect(publishTemplate).toHaveBeenCalledWith('t123', 'Primera publicación con changelog.');
      expect(submitTemplateForReview).not.toHaveBeenCalled();
      expect(mockNavigate).toHaveBeenCalledWith('/processes/proc-test-1', {
        replace: false,
        state: undefined,
      });
    }, { timeout: 10000 });
  }, 15000);

  it('handles Step 1 validation errors', async () => {
    await renderWizard();

    const continueBtn = screen.getByRole('button', { name: /Guardar y continuar →/ });
    fireEvent.click(continueBtn);

    await waitFor(() => {
      expect(screen.getByText('El nombre es obligatorio.')).toBeTruthy();
    });
    expect(createTemplate).not.toHaveBeenCalled();
  });

  it('allows moving back to previous steps', async () => {
    const mockTemplate = fullTemplate();
    (fetchBlocks as any).mockResolvedValue({
      data: [{
        id: 'b1',
        template_id: 't1',
        type: 'paragraph',
        title: 'B1',
        default_content: null,
        // Editable (no locked/modifiable empty-content constraint) so the
        // blocks step validates and the stepper allows navigating back.
        block_state: 'editable',
        mandatory: true,
        sort_order: 0,
      }],
    });

    await renderWizard({ template: mockTemplate });
    
    // We start at Step 1, but let's go to Step 2
    fireEvent.change(screen.getAllByPlaceholderText(/Nombre de la plantilla/i)[0], { target: { value: 'Modified' } });
    fireEvent.click(screen.getByRole('button', { name: /Guardar y continuar →/ }));

    await waitFor(() => {
      expect(screen.getByText(/Bloques \(/i)).toBeTruthy();
    }, { timeout: 10000 });

    // Espera a que los bloques terminen de cargar antes de retroceder:
    // `handleBackArrow` llama a `saveBlocks()` y la navegación depende del
    // estado de carga de bloques.
    await waitFor(() => expect(screen.getByText('B1')).toBeTruthy(), { timeout: 10000 });

    // Retroceder con la flecha «Volver» (handleBackArrow): es la navegación
    // hacia atrás soportada. El stepper solo permite saltar a pasos activos o
    // completados, y «Propiedades» no se marca como completado al avanzar.
    fireEvent.click(screen.getByLabelText('Volver'));

    await waitFor(() =>
      expect(screen.getAllByPlaceholderText(/Nombre de la plantilla/i)[0]).toBeTruthy(),
    );
  });

  it('una compartida no pasa de «Usuarios» sin validadores, y el autor puede ponerse él', async () => {
    (fetchMe as any).mockResolvedValue({
      data: {
        id: 'u1', email: null, name: 'Autora', locale: 'es',
        permissions: ['template.show', 'template.assign-review', 'template.review', 'document.review', 'block.index', 'block.show'],
      },
    });
    (fetchBlocks as any).mockResolvedValue({
      data: [{ id: 'b1', template_id: 't1', title: 'B1', default_content: null, block_state: 'editable', sort_order: 0 }],
    });
    await renderWizard({ template: fullTemplate({ visibility_level: 'global' }) });
    fireEvent.click(screen.getByRole('button', { name: /Bloques/ }));
    await waitFor(() => {
      expect(screen.getByText('B1')).toBeTruthy();
      expect((screen.getByRole('button', { name: /Guardar y continuar →/ }) as HTMLButtonElement).disabled).toBe(false);
    }, { timeout: 10000 });
    fireEvent.click(screen.getByRole('button', { name: /Guardar y continuar →/ }));
    await waitFor(() => expect(screen.getByText('Validadores de la plantilla (0)')).toBeTruthy(), { timeout: 10000 });

    fireEvent.click(screen.getByRole('button', { name: /Guardar y continuar →/ }));
    const dialog = await screen.findByRole('dialog');
    expect(dialog.textContent).toMatch(/Faltan un validador de la plantilla y otro de los documentos.*puedes ser tú/);
    fireEvent.click(screen.getByRole('button', { name: 'Entendido' }));

    for (const list of ['Validadores de la plantilla', 'Validadores del documento']) {
      fireEvent.click(screen.getByRole('button', { name: `Añadirme como validador: ${list}` }));
    }
    fireEvent.click(screen.getByRole('button', { name: /Guardar y continuar →/ }));

    await waitFor(() => expect(screen.getByRole('button', { name: 'Enviar a validar' })).toBeTruthy(), { timeout: 10000 });
    expect(syncTemplateValidators).toHaveBeenCalledWith('t1', ['u1']);
    expect(syncDocumentReviewers).toHaveBeenCalledWith('t1', ['u1']);
  }, 15000);

  it('shows leave guard when dirty', async () => {
    await renderWizard();

    const nameInput = screen.getAllByPlaceholderText(/Nombre de la plantilla/i)[0];
    fireEvent.input(nameInput, { target: { value: 'Some change' } });

    // Wait for RHF to flush the dirty flag before triggering the leave action.
    // El value del input se actualiza síncrono, pero `formState.isDirty` llega
    // en el siguiente render: hay que ceder un macrotask dentro de act().
    await waitFor(() => {
      expect((nameInput as HTMLInputElement).value).toBe('Some change');
    });
    await act(async () => {
      await new Promise((resolve) => setTimeout(resolve, 0));
    });

    fireEvent.click(screen.getByLabelText('Volver'));

    await waitFor(() => {
      expect(screen.getByText(/Tienes cambios sin guardar/i)).toBeTruthy();
    });
  });

});
