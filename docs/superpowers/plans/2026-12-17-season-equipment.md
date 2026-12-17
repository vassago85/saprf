# Season equipment page implementation plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Publish a year-switched page of the most common rifle, scope, and typed gear among everyone who scored that year and among each discipline's top 10.

**Architecture:** `SeasonEquipmentReport` reads scores, overall standings, and public rifles, and returns ranked lines. `SeasonEquipmentController` resolves the year and renders one Blade page. The public nav links to it.

**Tech Stack:** Laravel, Blade, Tailwind, Pest.

## Global Constraints

- Public `GET /season/{year?}`. No auth.
- Count a score when the user is linked, status is `valid`, `pending`, `lapsed`, or `non_member`, and the match type is `PR22` or `PRS` with `match_date` in that calendar year.
- Top 10 is overall standings: `province_id`, `division_id`, and `category_id` null, `rank` <= 10. Ties at 10 stay in.
- Only active rifles with `show_on_profile` and a `primary_series`. Latest `updated_at`, then higher id.
- Everyone counts a person once per value. Top 10 uses that series only.
- Text is trimmed, whitespace collapsed, and grouped case-insensitively. `MDT` and `MDT ACC` stay separate.
- Each list shows at most 10 values.
- Barrel length, twist, bullet weight, bullet type, and bullet description are not counted.
- No shooter names.

---

### Task 1: Report, page, and tests

**Files:**
- Create: `app/Services/SeasonEquipmentReport.php`
- Create: `app/Http/Controllers/SeasonEquipmentController.php`
- Create: `resources/views/season/equipment.blade.php`
- Modify: `routes/web.php`
- Modify: `resources/views/components/public-nav.blade.php`
- Test: `tests/Feature/SeasonEquipmentPageTest.php`

- [ ] **Step 1:** Write the failing Pest feature test for redirect, public versus private rifles, once-per-person counting, top-10 rank, case folding, separate chassis strings, bullet weight ignored, hidden empty lines, and 404.
- [ ] **Step 2:** Run `php artisan test tests/Feature/SeasonEquipmentPageTest.php` and confirm it fails.
- [ ] **Step 3:** Add the report, controller, view, route, and nav link.
- [ ] **Step 4:** Re-run the test and confirm it passes.

The user asked to build this in the current session, so this plan is executed inline rather than handed to a subagent.
