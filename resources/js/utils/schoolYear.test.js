// Run with: npm test
import { test } from "node:test";
import assert from "node:assert/strict";
import {
    currentMonthValue, monthLabel, schoolYearFirstDay, schoolYearLastDay, schoolYearMonths,
} from "./schoolYear.js";

const values = (date, selected) => schoolYearMonths(date, selected).map((m) => m.value);

test("1 January 2027 opens on January 2027, not August 2027", () => {
    const newYear = new Date(2027, 0, 1);
    assert.equal(currentMonthValue(newYear), "2027-01");
    assert.ok(!values(newYear).includes("2027-08"));
});

test("every day of three years opens on its own month, and that month is listed", () => {
    for (let d = new Date(2026, 0, 1); d.getFullYear() < 2029; d.setDate(d.getDate() + 1)) {
        const month = currentMonthValue(d);
        assert.equal(month, `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, "0")}`);
        const list = values(d);
        assert.equal(list.length, 12);
        assert.ok(list.includes(month), `${month} missing on ${d}`);
        assert.ok(schoolYearFirstDay(d).slice(0, 7) === list[0] && schoolYearLastDay(d).slice(0, 7) === list[11]);
    }
});

test("the year turns over in August", () => {
    assert.deepEqual([values(new Date(2027, 6, 31))[0], values(new Date(2027, 7, 1))[0]], ["2026-08", "2027-08"]);
    assert.equal(schoolYearLastDay(new Date(2026, 9, 1)), "2027-07-31");
});

test("a selected month outside the year is shown, once and in order", () => {
    const list = values(new Date(2027, 0, 1), ["2026-05", "2027-01", "junk"]);
    assert.equal(list[0], "2026-05");
    assert.equal(list.length, 13);
});

test("labels are in French", () => {
    assert.equal(monthLabel("2027-02"), "Février 2027");
    assert.equal(monthLabel("x"), "x");
});
