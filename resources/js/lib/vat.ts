export type VatMode = 'vat12' | 'none' | 'manual';

export const VAT_RATE = 0.12;

/**
 * Rounds to 2 decimals the way the server does, so screen and saved totals match.
 */
export const round2 = (value: number): number =>
    Math.round((value + Number.EPSILON) * 100) / 100;

export const asNumber = (value: string | number | null | undefined): number => {
    const number = Number(value ?? 0);

    return Number.isFinite(number) ? number : 0;
};

/**
 * Tax amount for a line. `taxableBase` is the line amount after discount.
 */
export const vatAmount = (
    mode: VatMode,
    taxableBase: number,
    manualTax: string | number | null | undefined,
): number => {
    if (mode === 'vat12') {
        return round2(taxableBase * VAT_RATE);
    }

    return mode === 'none' ? 0 : round2(asNumber(manualTax));
};

/**
 * Only the tax amount is stored, so the mode is inferred when a saved line is edited.
 */
export const detectVatMode = (
    taxableBase: number,
    tax: string | number | null | undefined,
): VatMode => {
    const amount = round2(asNumber(tax));

    if (amount === 0) {
        return 'none';
    }

    return amount === round2(taxableBase * VAT_RATE) ? 'vat12' : 'manual';
};
