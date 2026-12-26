import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import { LotFields } from '../lot-fields';

vi.mock('@/components/scanner/scan-button', async () => ({ ScanButton: (await import('@/tests/scan-button-mock')).ScanButton }));

const noop = vi.fn();

describe('LotFields', () => {
    it('marks the expiry date as required once a lot number is typed in a pharmacy', () => {
        render(<LotFields batchNumber="A1" expiresAt="" expiryRequired onChange={noop} errors={{}} />);

        expect(screen.getByText('Obligatoria para un lote de medicamentos.')).toBeTruthy();
    });

    it('does not ask for it while there is no lot number', () => {
        render(<LotFields batchNumber="" expiresAt="" expiryRequired onChange={noop} errors={{}} />);

        expect(screen.queryByText('Obligatoria para un lote de medicamentos.')).toBeNull();
    });

    it('keeps it optional when the business does not need it', () => {
        render(<LotFields batchNumber="A1" expiresAt="" expiryRequired={false} onChange={noop} errors={{}} />);

        expect(screen.getByText('Fecha de vencimiento del lote, si la tiene.')).toBeTruthy();
    });
});
