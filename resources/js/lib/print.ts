/**
 * About how many characters fit on one line of the PARTICULARS column of the A4 print sheets.
 */
const CHARACTERS_PER_LINE = 60;

/**
 * How many printed lines a description takes, counting its line breaks and long lines that wrap.
 */
export const printedLineCount = (text: string | null | undefined): number =>
    (text ?? '')
        .split('\n')
        .reduce(
            (total, line) =>
                total +
                Math.max(1, Math.ceil(line.length / CHARACTERS_PER_LINE)),
            0,
        );

/**
 * Empty rows to add so a short document fills the sheet like the paper form,
 * while long descriptions use up that space instead of pushing the page over.
 */
export const fillerRowCount = (
    minimumRows: number,
    descriptions: (string | null | undefined)[],
): number =>
    Math.max(
        0,
        minimumRows -
            descriptions.reduce(
                (total, description) => total + printedLineCount(description),
                0,
            ),
    );
