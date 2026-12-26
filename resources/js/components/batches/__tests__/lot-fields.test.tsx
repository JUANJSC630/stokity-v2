import { render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import { hasLotNumber, LotFields } from '../lot-fields';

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

describe('hasLotNumber', () => {
    it.each([
        ['A1', true],
        ['  A1  ', true],
        ['A'.repeat(64), true],
        ['A'.repeat(65), false],
        ['', false],
        ['   ', false],
    ])('says %j has a lot number: %s', (value, expected) => {
        expect(hasLotNumber(value)).toBe(expected);
    });

    it('does not ask for the date for a number the server would not take as a lot', () => {
        render(<LotFields batchNumber={'A'.repeat(65)} expiresAt="" expiryRequired onChange={noop} errors={{}} />);

        expect(screen.queryByText('Obligatoria para un lote de medicamentos.')).toBeNull();
    });
});
