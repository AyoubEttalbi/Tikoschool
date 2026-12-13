# Teacher wallet rules — what happens to teacher money, and why

**Applies to:** Tikoschool and Centre Red City (same rules, two codebases).
**Last change:** December 2026 — removal of the 7-day claw-back deadline.

This document is the reference for every action that moves money in or out of a
teacher's wallet: what the correct behaviour is, the scenarios it was checked
against, and the bugs that were fixed on the way. Read it before touching
`TeacherMembershipPaymentService`, `TeacherWalletService`, `InvoiceController`
(`update`, `destroy`) or `MembershipController` (`update`, `destroy`).

---

## 1. How the money flows (30-second version)

```
Offer (price, % per subject)
  └─ Membership (student + offer + teachers[{teacherId, subject}])
       └─ Invoice (one month in practice; amountPaid, rest)
            └─ TeacherMembershipPayment record (one per teacher × subject × invoice)
                 └─ teacher_wallet_entries  (append-only ledger)  →  teachers.wallet (cached sum)
```

- A teacher's share of an invoice = `amountPaid × subject %`.
- The current month is credited immediately; future months are queued in
  `months_rest_not_paid_yet` and credited by `teachers:process-monthly-payments`
  on the 1st.
- **Every** wallet movement is a ledger row written by `TeacherWalletService`
  (`credit()` / `debit()`). `wallet:check` verifies nightly that
  `teachers.wallet` = sum of the ledger.
- Paying a teacher in cash (Paiements page) is a `payout` ledger row: it empties
  the wallet, it does not change what an invoice "holds".

Production numbers when this was written (Dec 2026):

| | Tikoschool | Centre Red City |
|---|---|---|
| Paid invoices | 2,106 | 8,492 |
| … last paid more than 7 days ago | 1,826 | 8,212 |
| Teachers | 15 | 30 (14 active) |

Every paid invoice covers exactly **one month** (checked on both databases,
Sep 2026 onwards). "Invoice" and "month" can be read as the same thing below.

---

## 2. The rule (Dec 2026)

### 2.1 No deadline

> **Deleting an invoice ALWAYS takes the teachers' share back out of their
> wallets, however long ago it was paid.**

Before Dec 2026: after 7 days (counted from `last_payment_date`), the teachers
kept the money and only the unpaid future months were cancelled. Both clients
asked for the deadline to go. It is gone from the code entirely — there is no
`REVERSAL_DEADLINE_DAYS`, no "settled" money, no `confirm_keep_wallet`.

Invoices deleted **before** the change are history and are not touched: the
teachers keep what they kept then. The rule applies to every delete made after
deployment, old invoices included.

### 2.2 Already paid in cash → debt

> If the teacher was already paid that money in cash (wallet too low), the
> wallet goes **negative**. That is a debt: the teacher's next commissions fill
> it first.

Client decision (answer "1 = a"). Before, the debit was clamped at zero and the
dialog said "à récupérer à la main" — money nobody ever recovered.

Implementation: `TeacherWalletService::debit(..., $allowOverdraft / $allowDebt = true)`,
honoured only for correction reasons (`invoice.reversal`, `manual.adjustment`,
`invoice.reconcile`). A teacher with a negative wallet cannot be paid out until
new earnings bring it back above zero.

### 2.3 The protection is a confirmation, not a clock

> **Every action that takes money out of a wallet asks first.** Nothing is saved
> until someone clicks the red button. Who clicked is recorded.

How it works (`App\Support\WalletImpact`):

1. The first request runs the **real** action inside a database savepoint.
2. It measures the ledger rows the action wrote, netted per teacher.
3. It rolls everything back and shows a dialog with those exact numbers.
4. The dialog's button resubmits the same request with a confirm flag; only that
   request commits.

Because the dialog and the action are the same code, they cannot disagree.

| Action | Popup | Confirm flag |
|---|---|---|
| Delete a paid invoice | « Supprimer cette facture ? » → « Supprimer et reprendre » | `confirm_wallet_debit` |
| Edit an invoice so teachers get less (amount paid lowered, month removed) | « Enregistrer cette modification ? » → « Enregistrer et reprendre » | `confirm_wallet_debit` |
| Change a membership's teachers / student when money is paid (the offer is locked once there is an invoice, §2.6) | « Correction ou changement d'enseignant ? » (two buttons, §2.4) | `confirm_teachers_change` + `change_mode` |
| Delete / edit that moves no teacher money | none — works as before | — |

**Who sees what**

| | Admin | Assistant |
|---|---|---|
| Names of the teachers whose wallet is debited/credited | ✅ | ✅ (they must know whose wallet they touch) |
| Amounts per teacher, balance after, "(dette)" | ✅ | ❌ never (payroll) |
| « En confirmant, cette action est enregistrée à votre nom. » | ✅ | ✅ |

**Audit trail:** every confirmed debit writes an activity-log row
« Retrait portefeuille confirmé : … » with `action` (`invoice.delete`,
`invoice.update`, `membership.update`), `mode`, `confirmed_by`,
`confirmed_by_name`, `confirmed_by_role`, `confirmed_at`, the per-teacher nets and
the balance after. Responsibility is the person's, and it is on record.

### 2.4 Changing a teacher: correction or change from this month

Changing a membership's teacher is one of two different things, and only the
person saving knows which — so the dialog asks:

| Button | Meaning | What moves |
|---|---|---|
| **Corriger une erreur** | The wrong teacher was entered. | **Every** invoice is redone: the wrong teacher gives everything back (debt if already paid out), the right one is paid for every month. |
| **Changer à partir de ce mois** | A real change: the old teacher really taught until now. | Only invoices that still cover the current month or later (`isRunning()`). Finished months stay with the teacher who taught them; the new teacher is not paid for months they never taught. |

Both options are simulated and the dialog shows what each one does. When both do
the same thing (only the current month is billed) a single « Confirmer la
modification » button is shown. A confirm without a valid `change_mode` is treated
as unconfirmed (the dialog is shown again — the system never guesses).

The offer is **not** part of this choice any more: once a membership has an
invoice its offer is locked (§2.6).

### 2.5 Deleting a membership (changed 13 Dec 2026, after client feedback)

What decides is the **month** of each paid invoice, never its age:

| Paid invoice | On membership delete |
|---|---|
| **Running** — covers the current month or later (`isRunning()`) | **Blocks.** Delete that invoice first (its popup takes the teachers' share back), then the membership. |
| **Finished** — every month is over | **Does not block.** The teachers taught those months and keep the money: their payout rows are frozen (deactivated, queue emptied), **no wallet moves**, the invoices stay as history. Success popup « Adhésion supprimée » lists the kept invoices (teacher amounts admin-only); the activity log carries `finished_delete` with the kept amounts. |
| A paid payout row not on a live finished paid invoice (row on a trashed invoice, invoice edited down to 0) | **Blocks** — « régularisez manuellement ». |

Why: this is how assistants change a student's offer — delete the membership,
create a new one with the new offer. The first version of this change (10 Dec)
blocked every paid invoice, which made that impossible (client voice note, 12 Dec).

Note: a kept finished invoice deleted *later* finds no active payout row, so it
takes nothing back (the teachers already kept it when the membership was deleted).

### 2.6 The offer is locked once a membership has an invoice

The membership edit changes **teachers only**. Each invoice stores its own
`offer_id`, and the DB triggers `check_offer_consistency_before_insert/update`
require it to equal the membership's offer: switching the membership's offer made
every later edit of its old invoices fail with a database error. So:

- the edit form greys out the offer select with a note when the membership has
  invoices; the server refuses it too (« Offre non modifiable »);
- a membership with no invoice yet can still change offer freely (no money, no
  invoice to break);
- **to change offer: delete the membership (§2.5), create a new one.**

Deleting a **student** is a soft delete and moves no money (unchanged).

---

## 3. Scenarios (the ones the tests check)

Examples use 1-month invoices.

### Delete

| Scenario | Result |
|---|---|
| Paid 3 days ago, deleted | Popup → teacher's share taken back. |
| Paid 3 months / 1 year ago, deleted | Popup → share taken back (used to be kept). |
| Teacher already paid in cash (wallet 0) | Popup warns « passera en négatif » → wallet −share (debt). |
| Unpaid invoice (0 DH) | Deleted directly, no popup. |
| Partially paid (200 of 300) | Only the share of the 200 is taken back. |
| Two subjects, two teachers | Each loses only their own share. |
| One teacher teaching two subjects | Both subject records reversed. |
| Invoice billed in advance (future month) | Nothing credited yet → nothing taken; queued month cancelled, the cron never pays it. |
| Same invoice deleted twice / double click | Second time moves nothing (ledger-truth cap + idempotency). |

### Membership delete / offer change (today = 5 October)

| Scenario | Result |
|---|---|
| Paid August invoice only | Deleted. Teacher keeps August; invoice kept as history. |
| Paid August + paid October | Blocked: October « À supprimer d'abord », August « Conservée ». Delete October (popup, money back), then the membership. |
| Paid October only | Blocked until October is deleted. |
| Nothing paid | Deleted directly. |
| Edit: change the offer, membership has invoices | Refused, « Offre non modifiable » — delete + create instead. |
| Edit: change the offer, no invoice yet | Saved. |
| Old record deactivated while still holding money | Reported as « à régulariser » — never debited automatically. |

### Invoice edit

| Scenario | Result |
|---|---|
| Amount paid lowered (refund / typo) | Popup → share of the difference taken back. |
| A month removed (Sep+Oct → Sep) | Removed month leaves the record and the queue; the month that stays is **not** halved. |
| Amount raised / month added | No popup; teacher credited. |
| Date / note only | No popup, no money. |

### Teacher change (membership paid Sep → Dec, Ahmed → Sara on PC)

| Choice | Ahmed | Sara | Kept teacher |
|---|---|---|---|
| Corriger une erreur | gives back Sep–Dec (debt if paid out) | paid Sep–Dec | nets to zero |
| Changer à partir de ce mois | keeps Sep–Nov | paid Dec only | nets to zero |

Later edit of a **finished** month after « Changer à partir de ce mois » (e.g.
September refunded by half): the September teacher (Ahmed) is adjusted, **never**
the membership's new teacher — otherwise September would be paid twice
(`teachersForInvoice()`).

---

## 4. What was fixed (Dec 2026) and what is correct now

### Both projects

| # | Problem | Correct behaviour now |
|---|---|---|
| 1 | 7-day deadline: deleting an invoice older than 7 days left the money with the teachers. | Delete always takes it back (§2.1). |
| 2 | Wallet already paid out → claw-back refused, "à récupérer à la main". | Debt (negative wallet) absorbed by next earnings (§2.2). |
| 3 | Lowering an invoice took money from teachers silently, with no warning. | Popup first; confirmation logged (§2.3). |
| 4 | Invoice delete inside 7 days happened instantly, no confirmation. | Always a popup when money leaves a wallet. |
| 5 | A teacher swap could only mean one thing; a wrong-teacher correction on finished months left the money with the wrong teacher. | Correction / from-this-month choice (§2.4). |
| 6 | After a swap, editing an old finished invoice paid the **new** teacher for a month the old one taught (subject paid twice). | The teacher holding that month is settled instead (`teachersForInvoice()`). |
| 7 | The dialog's close button read « J'ai compris » even when it meant "cancel". | « Annuler » whenever there is something to confirm. |
| 8 | (13 Dec, Tikoschool, after the 10 Dec deploy) A membership with any paid invoice could not be deleted, so assistants could no longer change a student's offer (delete + create). | Finished months no longer block (§2.5). |
| 9 | Changing a billed membership's offer in the edit left its invoices on the old offer; the DB triggers then refused every later edit of those invoices. | Offer locked once there is an invoice (§2.6). |

### Centre Red City only (its engine is the 361f140 one — the newer ledger-truth engine was rolled back on 5 Nov 2026)

| # | Problem in CRC's engine | Fix |
|---|---|---|
| C1 | `debit()` could not record a debt. | Debt support ported from the newer engine (`$allowDebt`, correction reasons only; never mints money on a negative wallet). |
| C2 | Narrowing an invoice's months (Sep+Oct → Sep) kept October on the record and halved September (−75 DH wrongly). | Ledger-era records cover exactly the invoice's months; removed months leave the queue (`settlesAgainstLedger()`). |
| C3 | Lowering a **past** month's amount rewrote the record ("paid 30") but never debited the wallet (kept 60). | The excess is taken back (capped at what the ledger holds for the record, as a debt if paid out). |
| C4 | Deleting an invoice whose credit was partly a reconcile row (written without a subject) reversed only half. | The ledger slice includes the record's own rows (`payment_record_id`) — same fix as Tikoschool 7065. |
| C5 | After a teacher change, finished months were never re-paid (the reprocess only pays the current month). | The reprocess also runs `reconcilePaidMonthsForInvoice()` — the same second step an invoice edit runs. |

Tikoschool already had C1–C5 behaviour through its ledger-truth engine.

---

## 5. Known limits / open decisions

- ~~Offer change + "from this month", then editing an old invoice re-rated it~~ —
  gone: the offer of a billed membership can no longer change (§2.6).
- **Historical data is not rewritten.** Invoices deleted past the old 7-day window
  keep their outcome (statement status `kept_deleted`), and records deactivated
  with money still show « à régulariser » if their invoice is deleted.
- **A negative wallet blocks payouts** until earnings cover it — admins should
  expect negative balances on the Paiements page after corrections.

---

## 6. For developers

- One place decides "how much does this action take": the ledger.
  `WalletImpact::simulate()` (savepoint + rollback), `measure()` (for real),
  `since($ledgerId)`; `takesMoney()`, `movesMoney()`, `logConfirmation()`.
- Dialogs: `PaymentNotice::confirmWalletDebit()` and `chooseMembershipChange()`;
  amounts only when `auth()->user()->role === 'admin'`.
- Membership money path: `MembershipController::applyMembershipChange()` — reverse
  the invoices the mode covers (`TeacherMembershipPaymentService::invoicesForChange()`),
  re-point the membership, reprocess exactly those invoices. Used twice per edit
  (simulation, then for real).
- Do not reintroduce a time window anywhere in the reversal path. The membership
  delete keeps finished months by **month** (`isRunning()`), never by payment age —
  `TeacherMembershipPaymentService::freezeFinishedPayouts()` refuses a running
  invoice even if a caller skips the block.
- Tests: `MembershipChangeModeTest`, `PaymentNoticeDeliveryTest`,
  `PaymentScenarioInvoiceDeletionTest`, `MembershipDeleteMoneyTest`,
  `LedgerTruthTeacherSwapTest` / `LedgerTruthStatementTest` (Tikoschool),
  `CrcEngineMoneyFixesTest` (CRC).
- After deploying: `php artisan wallet:check`, `php artisan payouts:audit`
  (and `ledger:invariants` on Tikoschool).
