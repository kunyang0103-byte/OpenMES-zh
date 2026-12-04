import { describe, expect, it } from 'vitest';
import { packingLotChoices } from './packingLotChoices';

describe('packing lot choices', () => {
    const first = { id: 1, lot_number: 'A', quantity_available: 1 };
    const second = { id: 2, lot_number: 'B', quantity_available: 3 };
    const material = { required_qty: 2, candidates: [first, second] };

    it('presents the whole server split and a sufficient single-lot alternative', () => {
        const { options, initial } = packingLotChoices({
            ...material,
            proposed: [{ material_lot_id: 1, picked_qty: 1 }, { material_lot_id: 2, picked_qty: 1 }],
        });

        expect(initial).toBe('');
        expect(options.map(({ key, lots }) => [key, lots.map(({ id, pickedQty }) => [id, pickedQty])])).toEqual([
            ['proposal', [[1, 1], [2, 1]]],
            ['lot:2', [[2, 2]]],
        ]);
    });

    it('preselects a sufficient unique lot without duplicating its single-lot proposal', () => {
        const { options, initial } = packingLotChoices({ ...material, proposed: [{ material_lot_id: 2, picked_qty: 2 }] });
        expect(initial).toBe('lot:2');
        expect(options).toHaveLength(1);
    });

    it('requires explicit selection of a split and suppresses incomplete, stale, and duplicate-lot proposals', () => {
        const candidates = [first, { ...second, quantity_available: 1 }];
        const split = [{ material_lot_id: 1, picked_qty: 1 }, { material_lot_id: 2, picked_qty: 1 }];
        expect(packingLotChoices({ ...material, candidates, proposed: split }).initial).toBe('');
        expect(packingLotChoices({ ...material, candidates, proposed: split }).options).toHaveLength(1);
        expect(packingLotChoices({ ...material, candidates, proposed: [split[0], split[0]] }).options).toEqual([]);
        expect(packingLotChoices({ ...material, candidates: [first], proposed: split }).options).toEqual([]);
        expect(packingLotChoices({ ...material, candidates, proposed: [{ ...split[0], picked_qty: 0.5 }, split[1]] }).options).toEqual([]);
    });
});
