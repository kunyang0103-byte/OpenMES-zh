export function packingLotChoices(material) {
    const required = Number(material.required_qty);
    const lots = material.candidates ?? [];
    const byId = new Map(lots.map((lot) => [String(lot.id), lot]));
    const options = lots.filter((lot) => required > 0 && Number(lot.quantity_available) >= required)
        .map((lot) => ({ key: `lot:${lot.id}`, lots: [{ ...lot, pickedQty: required }] }));

    // The server's FIFO/FEFO recommendation may require several actual lots.
    const proposal = (material.proposed ?? []).map((pick) => ({
        lot: byId.get(String(pick.material_lot_id)), pickedQty: Number(pick.picked_qty),
    }));
    const validSplit = proposal.length > 1
        && new Set(proposal.map(({ lot }) => lot?.id)).size === proposal.length
        && proposal.every(({ lot, pickedQty }) => lot && pickedQty > 0 && pickedQty <= Number(lot.quantity_available))
        && Math.abs(proposal.reduce((total, { pickedQty }) => total + pickedQty, 0) - required) < 0.0001;
    if (validSplit) options.unshift({ key: 'proposal', lots: proposal.map(({ lot, pickedQty }) => ({ ...lot, pickedQty })) });

    return { options, initial: options.length === 1 && options[0].lots.length === 1 ? options[0].key : '' };
}
