# 01 — Current state (FY26-27, as of 30-Oct-2026)

Source: SHF app database (`disbursement_entries`, `loan_details`, `role_user`), pulled 30-Oct-2026. Amounts are **net disbursed**, by disbursement date.

## Monthly disbursement — Rajkot HQ

| Month | Loans disbursed | ₹ cr |
|---|---|---|
| Apr-26 | 11 | 3.99 |
| May-26 | 15 | 5.07 |
| Jun-26 | 49 | 17.18 |
| Jul-26 | 66 | **24.87** ← peak |
| Aug-26 | 50 | 18.03 |
| Sep-26 | 32 | 14.96 |
| Oct-26 (to 30th) | 22 | 9.13 |
| **Apr–Oct** | **245** | **≈ 93.2** |

- **FY26-27 target: ₹250 cr.** To reach it, Nov-26 to Mar-27 needs **≈ ₹31 cr/month**, above the best month so far.
- At ₹20 cr/month for the rest of the year (the model's HQ assumption), the year closes at about **₹193 cr (77% of target)**.
- **Open question:** is all of Sep/Oct entered in the app? Navratri fell in October and Diwali is 8-Nov-2026, so part of the dip may be seasonal or loans not yet entered. Confirm before treating the trend as real.

## Book profile
- **376 loans** in the system, all in the "Rajkot Main Office" branch.
- **Average loan size ₹46.1 lakh**, high for a tier-2 city, so the mix leans to LAP and bigger home loans.
- Every loan's location is "Rajkot" (25 have none). **The app can't yet show which towns customers come from**; see 07-risks-and-kpis.md.

## Advisor productivity (Apr–Oct 2026)

| Advisor | Loans | ₹ cr | ≈ ₹ cr/month |
|---|---|---|---|
| Milan Dholakiya | 47 | 19.13 | ~3.0 |
| Dipak Virani | 33 | 16.61 | ~2.6 |
| Jaydeep Theshiya | 27 | 13.11 | ~2.1 |
| Kuldeep Vaishnav | 29 | 9.26 | ~1.3 |
| Hardik Nasit | 26 | 9.03 | ~1.4 |
| Jayesh Mori | 23 | 6.57 | ~1.2 |
| Nitin Faldu | 15 | 6.26 | ~1.0 |
| Chirag Dholakiya | 19 | 6.14 | ~1.0 |
| Rahul Marakana | 15 | 4.58 | ~0.7 |

**What this means for the branch model:**
- A **typical** advisor does about **₹1.2 cr/month**; the **top 3** do **₹2–3 cr/month**.
- **3 typical advisors + a Branch Head who also sells ≈ ₹5 cr/month.** So ₹5 cr is a realistic mature level for an average team, and a stretch for month 3.
- ₹10 cr/month with 3 advisors needs every one of them at top-3 level, which is why the plan adds a 4th advisor at ₹7.5 cr.
- **Your best advisors are your future Branch Heads.** Milan, Dipak and Jaydeep are the natural candidates for Morbi, Jamnagar and Rajkot-2. Plan their replacements at HQ before promoting them.

## Team today (active users by role)

| Role | Count |
|---|---|
| Mortgage Advisor (loan_advisor) | 9 |
| Bank employee (bank-side users) | 8 |
| Bank Services Executive (office_employee) | 3 |
| Branch Head (branch_manager) | 2 |
| BDH | 1 |
| Admin / Super admin | 2 |
| Connector | 1 |

The bank employees are lender staff using the app, not SHF payroll. SHF's own team is roughly the 14 in your plan.

## Payout slabs (from the app)
Product payout slabs range **0.40% to 1.25%** of disbursement, by product and volume tier. The model uses a **0.6% blended rate**. Replace it with the real average from your payout runs (Payout module → total payout ÷ total settled disbursement).

## Market backdrop (Gujarat)
- Home loan **accounts fell 42% year-on-year** in the Dec-2025 quarter (1.75 lakh → 1.01 lakh), but **disbursal value rose**: fewer, bigger loans. [DeshGujarat, Feb-2026](https://deshgujarat.com/2026/02/27/gujarat-housing-market-sees-slowdown-home-loan-accounts-fall-42-in-dec-quarter)
- Q1 FY25: borrowers down from 1.5 lakh to 1.01 lakh while disbursals rose 32%; average loan size more than doubled. [RealtyPlus](https://www.rprealtyplus.com/news-views/home-loan-takers-drop-39-disbursalsjump32-in-gujarat-118007.html)
- 2025 housing sales: Ahmedabad 51,148 units (−8%), Surat −15%, Vadodara −19%. Ahmedabad, Gandhinagar, Vadodara and Surat made up 63% of sales across the top-15 tier-2 cities. [PropEquity via PropNewsTime](https://propnewstime.com/latestnewsstories/MjYzODY=/housing-sales-in-top-15-tier-2-cities-dip-10--in-2025-launches-fall-6--propequity)

**Implication:** the market rewards **bigger loans, LAP and self-employed customers**. That matches SHF's ₹46 lakh average and its proprietor/partnership/company document handling. Plan productivity in **₹ cr per advisor, not files per advisor**.
