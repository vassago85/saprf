# Season equipment page

**Date:** 2026-12-17
**Status:** Approved in chat, pending spec review

## Problem

SAPRF wants a public page of what shooters used in a season: rifle brand, scope brand, chassis, and the other gear lines on a rifle profile. The numbers have to change when a visitor picks another year, and when new scores or rifles are saved. 2026 and 2027 use the same page.

Individual rifles stay on each shooter's public profile. This page shows counts only. It does not name shooters.

## Decision

One public page, `GET /season/{year?}`. The year in the URL is the season. Omitting the year redirects to the latest calendar year that has a linked rimfire or centrefire score. When no year has a qualifying score, `/season` renders an empty page and does not redirect.

A link labelled **Season** sits in the public nav after Standings, on desktop and in the mobile menu.

The page reads the database on each request. Nothing is stored in a separate totals table.

## Who is counted

A shooter counts for a year when they have a score with a linked user, status `valid`, `pending`, `lapsed`, or `non_member`, on a match whose type is `PR22` or `PRS` and whose match date falls in that calendar year.

The page has three groups:

- **Everyone** — those shooters.
- **Centrefire top 10** — overall national standings for `PRS` and that season: `province_id` and `division_id` are null, and `rank` is 10 or better. A tie at rank 10 stays in the group, so the group can be larger than 10.
- **Rimfire top 10** — the same rule for `PR22`.

If a top-10 table has no rows, that group says the standings are not published yet and its lists are empty.

## Which rifle

Gear comes only from an active rifle the shooter has chosen to show on their public profile (`is_active` and `show_on_profile`), with `primary_series` set to the series being counted.

For Everyone, a shooter is counted through each series they actually scored that year. A person who shot both can contribute a rimfire rifle and a centrefire rifle. A value still counts once per person in Everyone, even if both rifles carry it.

For a top-10 group, only the rifle for that series is used.

When a shooter has two public rifles for the same series, the one with the latest `updated_at` is used, then the higher id. A rifle that is not shown on the public profile is ignored. There is no fallback to an unmarked rifle.

## What is ranked

Each group ranks these lines independently. A line is hidden in a group when nobody in that group has a value. A line is hidden on the page when all three groups are empty.

Picked from the shared lists:

- **Rifle brand** — `firearm_makes.name` through `firearm_make_id`.
- **Scope brand** — `optic_makes.name` through `optic_make_id`. When the make id is empty and `optic_make` has text, that text is used.

Typed in, counted as the whole value:

- Chassis — `chassis_description`
- Action — `action_description`
- Barrel — `barrel_description` only. Barrel length and twist rate are not brands and are not counted.
- Trigger — `trigger_description`
- Muzzle brake — `muzzle_brake_description`
- Scope mount — `scope_mount_description`
- Bipod — `bipod_description`
- Magazine — `magazine_description`
- Bag — `bag_description`
- Bullet manufacturer — `bullet_make` only. Weight, type, and the free bullet description are not counted.
- Powder — `powder_description`
- Brass — `brass_description`
- Rangefinder — `rangefinder_description`
- Chronograph — `chronograph_description`
- Tripod — `tripod_description`
- Gunsmith — `gunsmith_description`

Text is trimmed and internal whitespace is collapsed to a single space. Values that differ only by letter case are one entry. The label shown is the spelling used by the most shooters. If those counts tie, the spelling that sorts first is shown. `MDT` and `MDT ACC` stay separate.

Each list shows at most 10 values, ordered by shooter count, then by label. Each row is the label and the number of shooters. Under the list: how many people in that group shared any value for the line, out of how many people are in the group.

## Page behaviour

The header shows the year, how many shooters recorded a score, and how many of them have a public rifle in a series they shot.

The year control is a row of links to `/season/{year}` for every year that has at least one qualifying score, newest first. A non-year segment, or a year with no qualifying score, returns 404.

The layout is the existing public layout. Sections stack on a narrow screen. No shooter names, clubs, or provinces are shown.

## Where the logic lives

`App\Services\SeasonEquipmentReport` builds the three groups and the ranked lines. The controller only resolves the year, calls the report, and renders the view. The report is the only place that knows score status, standings scope, and field mapping.

## Tests

A Pest feature test covers:

- `/season` redirects to the latest year that has a qualifying score.
- A public rifle on a shooter with a score in that year is counted.
- A rifle with `show_on_profile` false is not counted.
- The same person with the same brand on a rimfire rifle and a centrefire rifle counts once in Everyone.
- A standing ranked 11 is outside the top 10. A tie at rank 10 is inside.
- `Hodgdon` and `hodgdon` are one powder. `MDT` and `MDT ACC` are two chassis values.
- A bullet weight does not appear as a bullet manufacturer.
- A line nobody filled is absent.
- An unknown year returns 404.

## Out of scope

Province and club shooter totals, calibre, rifle model, scope model, barrel length, twist rate, named top-10 loadouts, and a stored totals table.
