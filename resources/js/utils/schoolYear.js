/**
 * The billing school year: August to July.
 *
 * Single home of this rule for the invoice form. It used to be written out five times
 * there, and two copies were wrong: from January to July a new invoice opened on August of
 * the CURRENT calendar year, i.e. the next school year. On 1 January 2027 the form offered
 * « 01/08/2027 » with no month ticked — that month is not even in the list — and invoices
 * were saved for August 2027.
 */
const MONTH_NAMES = [
    "Janvier", "Février", "Mars", "Avril", "Mai", "Juin",
    "Juillet", "Août", "Septembre", "Octobre", "Novembre", "Décembre",
];

const AUGUST = 7; // 0-based, like Date.getMonth()

const monthValue = (year, monthIndex) =>
    `${year}-${String(monthIndex + 1).padStart(2, "0")}`;

/** Calendar year in which the school year containing `date` started. */
export const schoolYearStart = (date) =>
    date.getMonth() >= AUGUST ? date.getFullYear() : date.getFullYear() - 1;

/** "2027-01" for any day of January 2027. Always inside schoolYearMonths(date). */
export const currentMonthValue = (date) =>
    monthValue(date.getFullYear(), date.getMonth());

/** "2026-08-01" */
export const schoolYearFirstDay = (date) => `${schoolYearStart(date)}-08-01`;

/** "2027-07-31" */
export const schoolYearLastDay = (date) => `${schoolYearStart(date) + 1}-07-31`;

/** "2026-09" -> "Septembre 2026". Returns malformed input unchanged. */
export const monthLabel = (value) => {
    const match = /^(\d{4})-(0[1-9]|1[0-2])$/.exec(String(value ?? ""));
    return match
        ? `${MONTH_NAMES[Number(match[2]) - 1]} ${match[1]}`
        : String(value ?? "");
};

/**
 * The months the picker shows: the twelve of the school year, plus any selected month that
 * falls outside them (an old invoice being edited). A month that is billed but not shown
 * cannot be noticed or unticked — which is how the August 2027 invoices got through.
 */
export const schoolYearMonths = (date, selected = []) => {
    const start = schoolYearStart(date);
    const values = Array.from({ length: 12 }, (_, i) =>
        monthValue(start + Math.floor((AUGUST + i) / 12), (AUGUST + i) % 12),
    );
    const extra = selected.filter((m) => /^\d{4}-(0[1-9]|1[0-2])$/.test(m));

    return [...new Set([...values, ...extra])]
        .sort()
        .map((value) => ({ value, label: monthLabel(value) }));
};
