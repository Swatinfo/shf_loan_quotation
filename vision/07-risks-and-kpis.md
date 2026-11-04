# 07 — Risks, early-warning KPIs and what to track in the SHF app

## Top risks

| # | Risk | Likelihood | Impact | What we do about it |
|---|---|---|---|---|
| 1 | **HQ not stable before expanding.** Rajkot is at ₹9–15 cr/month (Sep–Oct) against a ₹25 cr+ need | High | High | Milestone M1 (HQ at ₹25 cr for 2 months) before Morbi opens. Don't take the top-3 advisors out of HQ without replacements. |
| 2 | **Branch Head quality.** One weak Branch Head can sink a branch | High | High | Promote proven internal advisors first. No credible Branch Head → no branch. |
| 3 | **Ramp slower than plan** (₹5 cr by month 3 is aggressive) | High | Medium | Breakeven is ₹3.2 cr. The gates mean costs only rise with volume. Stagger openings. |
| 4 | **Too many openings at once** stretching management | Medium | High | Zonal Head in post before each zone opens. 2–3 months between openings. |
| 5 | **Gujarat housing slowdown** (accounts −42% YoY, Dec-2025 quarter) | Medium | Medium | Lean on LAP, balance transfers and business-owner customers. Track ₹ per file, not file count. |
| 6 | **Industry shocks**: ceramics (Morbi), diamonds (Surat, Bhavnagar) | Medium | Medium | Diversify across zones. Tighter income checks for at-risk sectors. |
| 7 | **Lenders cutting payouts** or changing slabs | Medium | High | Several lenders per product. Volume-tier slabs reward company-wide scale, so centralise volume reporting. |
| 8 | **Advisors poached** by competitors or banks | Medium | Medium | Incentive pool, a visible path to Branch Head, and fast payouts to advisors and connectors. |
| 9 | **Fraud or poor lead quality** in new cities | Medium | High | Central check of documents before login. Track log-in → sanction → disbursal conversion per advisor. |
| 10 | **NBFC capital shortfall** | High | High | Start the capital plan in FY28-29 (see doc 06). |
| 11 | **Owner bandwidth** | High | High | Zonal Heads from 2027, Regional Head from 2029. The owner moves to NBFC work. |

## Early-warning KPIs (review monthly, per branch)

| KPI | Healthy | Warning | Source in the SHF app |
|---|---|---|---|
| Disbursed ₹ cr / month vs gate target | ≥ target | < 70% of target | Disbursement entries by branch |
| Pipeline (logged-in, not yet disbursed) | ≥ 2× monthly target | < 1× | Loans by current stage |
| ₹ cr per advisor per month | ≥ 1.5 | < 1.0 | Loans by assigned advisor |
| Log-in → disbursal conversion | ≥ 65% | < 50% | Loan status (rejected/cancelled vs completed) |
| Lead → disbursal time | ≤ 45 days | > 60 days | Stage timeline |
| DVR visits per advisor per day | ≥ 4 | < 2 | DVR module |
| Follow-ups overdue | < 10% | > 25% | DVR follow-ups |
| Connector share of business | 30–60% | > 80% (dependent) or < 10% (not built) | Connector loans (quotation.user_id) |
| Settled vs disbursed gap (OTC pending) | < 5% | > 15% | OTC status on disbursement entries |
| Payout received vs expected | ≥ 95% | < 85% | Payout runs / reconcile |
| Branch operating profit | ≥ 0 by month 4 | < 0 after month 6 | Monthly P&L (outside the app) |

## App changes worth planning (not built — for discussion)

These would make the vision measurable inside the SHF app. They are code changes, so each would be scoped and approved separately.

1. **Branch-wise disbursement and gate dashboard.** Monthly ₹ cr per branch against its gate target, with "2 consecutive months" flags for Gate 1 and Gate 2. The data already exists (`loan_details.branch_id`, `disbursement_entries`).
2. **Customer town/taluka** on quotations and loans (today every loan shows "Rajkot"), so outpost decisions use real demand data.
3. **Outpost as a branch type** (parent branch link), so outpost volume rolls up into the parent's gates.
4. **Advisor productivity report**: ₹ cr/month, conversion and time-to-disburse per advisor, to pick future Branch Heads.
5. **Product-mix report** (home loan vs LAP vs balance transfer) by branch. This decides HFC vs NBFC-ICC in FY28-29.
6. **Zone level** in reporting, so Zonal Heads see their branches together (the Zonal/Regional Head roles already exist).
