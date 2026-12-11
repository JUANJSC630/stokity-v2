import { fireEvent, render, screen } from '@testing-library/react';
import { describe, expect, it, vi } from 'vitest';
import { DrugInfoFields, emptyDrugInfo } from '../drug-info-fields';
import { DrugInfoSummary } from '../drug-info-summary';

vi.mock('@inertiajs/react', () => ({
    Link: ({ href, children, ...rest }: { href: string; children: React.ReactNode }) => (
        <a href={href} {...rest}>
            {children}
        </a>
    ),
}));

describe('DrugInfoFields', () => {
    it('reports each field change and shows its error', () => {
        const onChange = vi.fn();
        render(<DrugInfoFields data={emptyDrugInfo()} errors={{ laboratory: 'El laboratorio es muy largo.' }} onChange={onChange} />);

        fireEvent.change(screen.getByLabelText('Principio activo'), { target: { value: 'Ibuprofeno' } });

        expect(onChange).toHaveBeenCalledWith('active_ingredients', 'Ibuprofeno');
        expect(screen.getByText('El laboratorio es muy largo.')).toBeInTheDocument();
    });

    it('fills empty strings for missing values', () => {
        expect(emptyDrugInfo({ active_ingredients: 'Loratadina', laboratory: null })).toEqual({
            active_ingredients: 'Loratadina',
            concentration: '',
            dosage_form: '',
            laboratory: '',
            sanitary_registration: '',
        });
    });
});

describe('DrugInfoSummary', () => {
    it('lists only the filled fields and the same-ingredient products', () => {
        render(
            <DrugInfoSummary
                drugInfo={{
                    active_ingredients: 'Ibuprofeno',
                    concentration: '400 mg',
                    dosage_form: null,
                    laboratory: null,
                    sanitary_registration: null,
                }}
                sameIngredient={[
                    {
                        id: 9,
                        name: 'Ibuprofeno MK',
                        code: 'MK1',
                        sale_price: 1800,
                        stock: 4,
                        drug_info: { active_ingredients: 'Ibuprofeno', concentration: '400 mg' },
                    },
                ]}
            />,
        );

        expect(screen.getByText('Principio activo')).toBeInTheDocument();
        expect(screen.queryByText('Laboratorio')).not.toBeInTheDocument();
        expect(screen.getByRole('link', { name: /Ibuprofeno MK/ })).toHaveAttribute('href', '/products/9');
    });

    it('invites to fill the data when the product has none', () => {
        render(<DrugInfoSummary drugInfo={null} sameIngredient={[]} />);

        expect(screen.getByText(/Sin datos del medicamento/)).toBeInTheDocument();
    });
});
