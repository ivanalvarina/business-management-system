/**
 * Asks why a document is being rejected, cancelled or closed. Returns null when the user cancels or leaves it empty.
 */
export function askReason(
    documentLabel: string,
    action: 'rejecting' | 'cancelling' | 'closing' = 'rejecting',
): string | null {
    const remarks = window.prompt(
        `Reason for ${action} this ${documentLabel}:`,
    );

    if (remarks === null) {
        return null;
    }

    if (remarks.trim() === '') {
        window.alert(`Please give a reason for ${action}.`);

        return null;
    }

    return remarks.trim();
}
