/*
 * SAPRF Match Director Cost Survey — client module.
 *
 * Mounts into #md-cost-survey using the <script id="md-cost-survey-config">
 * JSON block the Blade view emits. Replaces the HTML prototype's
 * mailto / download / localStorage flow with:
 *
 *   - Server autosave (POST /surveys/match-director-costs/draft)
 *   - Submit (POST /surveys/match-director-costs) carrying a
 *     sessionStorage-scoped submission_uuid so double-taps and network
 *     retries collapse to the same row.
 *   - A "already submitted elsewhere" + "survey closed" surface for the
 *     server's 409 / 423 responses.
 *
 * The cost / break-even / scenario calculations are faithful ports of
 * the HTML prototype's helpers; the server's calculator mirrors them
 * exactly so the authoritative stored results match what the respondent
 * saw at submit time.
 */

const root = document.getElementById('md-cost-survey');
if (root) {
    const configScript = document.getElementById('md-cost-survey-config');
    const config = configScript ? JSON.parse(configScript.textContent || '{}') : {};
    mount(root, config);
}

function mount(host, config) {
    const {
        csrf,
        endpoints = {},
        constants = {},
        draft,
        alreadySubmitted,
        submittedAt,
        closesAt,
        noticeMessage,
    } = config;

    const formats = constants.formats || [];
    const disciplineLabels = constants.disciplineLabels || { CF: 'Centrefire (CF)', PR22: 'PR22' };
    const provinces = constants.provinces || [];
    const personnelCosts = constants.personnelCosts || {};
    const sections = Object.entries(constants.sections || {});
    const figures = constants.figures || {};
    const rates = constants.rates || {};

    const bases = {
        attendee: 'Per attendee',
        attendee_day: 'Per attendee/day',
        revenue: '% of entry revenue',
    };

    const blank = () => ({
        basis: '', province: '', subtype: '', stages: '',
        paidMain: '', feeMain: '', paidClub: '', feeClub: '', free: '',
        ...Object.fromEntries(Object.keys(figures).map(key => [key, ''])),
        // SAPRF, Platform and PayFast fees aren't MD-editable any more —
        // the server computes them from locked rates and the entry
        // counts. `deductions: {}` stays on the shape so legacy drafts
        // (which may still carry a deductions block) hydrate without
        // throwing; nothing in the new UI touches it.
        observations: '', expenses: {}, deductions: {},
        directShare: '0',
        // Optional "full cost picture" fields — unpaid volunteer time,
        // donated items, what shooters got, share of reusable equipment
        // cost allocated to this match. Let SAPRF compare volunteer-run
        // and paid matches on a fair footing. All optional, not validated.
        volunteerHours: '', volunteerRate: '',
        donatedValue: '',
        shooterReceived: '',
        reusableShare: '',
        // Blank costs ≠ zero. MDs who submit with income filled in but
        // costs missing shouldn't look like the match made a R29 000
        // profit. '' = unanswered (blocks submit), 'complete' = every
        // bill captured, 'incomplete' = some missing (flagged as
        // provisional in the live panel, review and admin export),
        // 'none' = the match genuinely had no costs (free venue,
        // donated prizes, volunteer staff).
        costsCompleteness: '',
    });

    const emptyState = () => ({
        respondent: {
            // Discipline + formats start empty so a PR22 MD or a
            // national-only MD can't accidentally submit the "Centrefire
            // + Provincial / Club" defaults the previous build carried
            // through. Submit is blocked until they pick.
            name: '', organisation: '', disciplines: '', notes: '',
            formats: [],
        },
        profiles: Object.fromEntries(formats.map(format => [format.id, { CF: blank(), PR22: blank() }])),
    });

    let state = emptyState();
    if (draft && typeof draft === 'object' && draft.respondent && draft.profiles) {
        state.respondent = { ...state.respondent, ...draft.respondent };
        if (!Array.isArray(state.respondent.formats)) {
            state.respondent.formats = [];
        }
        for (const format of formats) {
            for (const code of Object.keys(disciplineLabels)) {
                const sourceProfile = draft.profiles?.[format.id]?.[code];
                if (sourceProfile && typeof sourceProfile === 'object') {
                    state.profiles[format.id][code] = { ...blank(), ...sourceProfile };
                }
            }
        }
    }

    let currentFormat = selectedFormats()[0]?.id || 'review';
    let currentDiscipline = activeDisciplines()[0];
    let autosaveTimer;
    let autosavePending = Promise.resolve();
    let submitInFlight = false;

    const submissionKey = 'saprf.md-cost-survey.submission-uuid';
    const submissionUuid = (() => {
        try {
            const existing = sessionStorage.getItem(submissionKey);
            if (existing) return existing;
            const fresh = crypto.randomUUID();
            sessionStorage.setItem(submissionKey, fresh);
            return fresh;
        } catch (err) {
            return crypto.randomUUID();
        }
    })();

    host.innerHTML = `
        <div class="shell">
            <div class="masthead">
                <div>
                    <div class="brand">SAPRF</div>
                    <div class="muted" style="font-size:.8rem;">Match Director Cost Survey</div>
                </div>
                <div class="actions">
                    <span id="md-save-status" class="save-status" role="status"></span>
                </div>
            </div>
            <section id="respondent" class="panel" aria-labelledby="respondent-title"></section>
            <nav id="nav" class="nav" aria-label="Survey sections"></nav>
            <p id="feedback" class="notice" role="status" tabindex="-1"></p>
            <div id="workspace"></div>
            <p class="help" style="margin-top:1rem;">
                ${noticeMessage ? escapeHtml(noticeMessage) : ''}
            </p>
        </div>
    `;

    const $ = (id) => host.querySelector('#' + id);

    // First paint happens at the end of mount(), after every `const`
    // helper has initialised. Calling render helpers earlier would hit
    // the TDZ for `currentProfile` / `isProv` / etc. and throw silently,
    // leaving the nav and workspace blank with only the respondent block
    // rendered — the exact symptom MDs reported on the live site.

    // ── Helpers (ports from the HTML prototype) ─────────────────────────

    function activeDisciplines() {
        const selection = state?.respondent?.disciplines || '';
        if (selection === 'both') return ['CF', 'PR22'];
        if (selection === 'CF' || selection === 'PR22') return [selection];
        return [];
    }

    function selectedFormats() {
        const picked = Array.isArray(state?.respondent?.formats) ? state.respondent.formats : [];
        return formats.filter(format => picked.includes(format.id));
    }

    function number(value) {
        if (value === '' || value == null) return null;
        const parsed = Number(value);
        return Number.isFinite(parsed) && parsed >= 0 ? parsed : null;
    }
    const count = (value) => Number.isInteger(number(value)) ? number(value) : null;
    const total = (value) => number(value) ?? 0;
    const percent = (value) => Math.min(100, total(value)) / 100;
    const currency = new Intl.NumberFormat('en-ZA', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const money = (value) => value == null ? '—' : 'R ' + currency.format(value);

    function escapeHtml(value) {
        return String(value ?? '').replace(/[&<>"']/g, (ch) => ({
            '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
        })[ch]);
    }

    const currentProfile = () => state.profiles[currentFormat][currentDiscipline];
    const isProv = (format) => format.id === 'provincial_club';
    const hasClub = (profile, format) => isProv(format) && ['club', 'combined'].includes(profile.subtype);
    const hasMain = (profile, format) => !isProv(format) || ['provincial', 'combined'].includes(profile.subtype);
    const basisLabel = (basis) => ({ actual: 'Actual', estimated: 'Estimated', na: 'Not applicable' })[basis] || 'Not started';
    const entered = (value) => value != null && value !== '';
    const usesQuantity = (record) => ['quantity', 'unitPrice', 'paidDays'].some(k => entered(record[k]));

    function personnelAmount(record) {
        const qty = count(record.quantity);
        const unit = number(record.unitPrice);
        const paidDays = entered(record.paidDays) ? count(record.paidDays) : 1;
        return qty == null || unit == null || !paidDays ? null : qty * unit * paidDays;
    }

    function hasAtLeastTwoWords(value) {
        return (String(value || '').trim().split(/\s+/).filter(s => s.length >= 2).length >= 2);
    }

    function validation(profile, format) {
        if (profile.basis === 'na') return [];
        // An empty basis means the MD hasn't started this format yet.
        // Not an error — just skipped on submit. The `anyAnswered` check
        // in responseIssues() still blocks a wholly-empty submission.
        if (!profile.basis) return [];
        const issues = [];
        if (!profile.province) issues.push('Choose a province.');
        if (isProv(format) && !profile.subtype) issues.push('Choose provincial, club or combined.');
        if (count(profile.stages) === null || count(profile.stages) < 1) issues.push('Enter the number of stages.');
        if (count(profile.free) === null) issues.push('Enter free entries, including zero.');
        if (!['complete', 'incomplete', 'none'].includes(profile.costsCompleteness)) {
            issues.push('Say whether your costs are complete, some are missing, or there were none for this match.');
        }
        if (hasMain(profile, format)) checkPaid('Main', isProv(format) ? 'provincial' : 'national');
        if (hasClub(profile, format)) checkPaid('Club', 'club');
        const attendance = attendanceFor(profile, format);
        if (attendance === 0) issues.push('Enter at least one paid or free attendee.');
        if (hasClub(profile, format) && (number(profile.directShare) === null || number(profile.directShare) > 100)) {
            issues.push('Enter a direct club payment share from 0 to 100%.');
        }
        // Name the offending money field instead of a lumped
        // "non-negative" message — MDs can't act on a message that
        // doesn't say which input is wrong.
        const expenseLabels = Object.fromEntries(sections.flatMap(([, names]) => Object.entries(names)));
        for (const key of Object.keys(figures)) {
            if (profile[key] !== '' && number(profile[key]) === null) {
                issues.push((figures[key] || key) + ' must be a non-negative number.');
            }
        }
        for (const [key, record] of [...Object.entries(profile.expenses), ...Object.entries(profile.deductions)]) {
            const label = personnelCosts[key] || expenseLabels[key] || key;
            if (usesQuantity(record)) {
                if (personnelAmount(record) == null) issues.push(label + ' needs a whole quantity, a cost each and a positive whole number of days if used.');
                continue;
            }
            if (['fixed', 'daily', 'unit'].some(part => entered(record[part]) && number(record[part]) === null)) {
                issues.push(label + ' must be a non-negative number in every column you filled in.');
            }
            if (record.basis === 'revenue' && total(record.unit) > 100) issues.push(label + ' percentage cost line must be 100% or less.');
        }
        return Array.from(new Set(issues));

        function checkPaid(suffix, label) {
            const paid = count(profile['paid' + suffix]);
            if (paid === null) issues.push('Enter paid ' + label + ' entries, including zero.');
            if (paid > 0 && !(number(profile['fee' + suffix]) > 0)) issues.push('Enter a positive average fee for paid ' + label + ' entries.');
        }
    }

    function attendanceFor(profile, format) {
        if (isProv(format) && !profile.subtype) return null;
        const main = hasMain(profile, format) ? count(profile.paidMain) : 0;
        const club = hasClub(profile, format) ? count(profile.paidClub) : 0;
        const free = count(profile.free);
        return [main, club, free].includes(null) ? null : main + club + free;
    }

    function costModel(records, days) {
        const result = { fixed: 0, perAttendee: 0, revenueRate: 0 };
        for (const record of records) {
            if (usesQuantity(record)) {
                result.fixed += personnelAmount(record) ?? 0;
                continue;
            }
            result.fixed += total(record.fixed) + total(record.daily) * days;
            if (record.basis === 'revenue') result.revenueRate += total(record.unit) / 100;
            else result.perAttendee += total(record.unit) * (record.basis === 'attendee_day' ? days : 1);
        }
        return result;
    }

    const lineCost = (model, attendance, revenue) =>
        model.fixed + model.perAttendee * attendance + model.revenueRate * revenue;

    // Mirror of the server's `paymentsFor()`. The three fee lines split
    // asymmetrically between provincial and club:
    //   - Provincial: R50 SAPRF + R50 Platform + PayFast on every entry
    //     (never affected by `direct`).
    //   - Club via PayFast (clubPaid × (1 − direct) entries): 3% SAPRF
    //     + 3% Platform of club fee + PayFast.
    //   - Club self-managed / direct (clubPaid × direct): zero fees of
    //     any kind — no SAPRF, no Platform, no PayFast.
    //   - Payout R8.70 once if anything settles through PayFast.
    function paymentsFor(mainPaid, clubPaid, mainFee, clubFee, direct) {
        const clubViaPayFast = clubPaid * (1 - direct);
        const gatewayPaid = mainPaid + clubViaPayFast;
        const gatewayRevenue = mainPaid * mainFee + clubViaPayFast * clubFee;

        const provincialFederation = mainPaid * rates.federationFlat;
        const provincialPlatform = mainPaid * rates.platformFlat;
        // Club SAPRF + Platform only apply to the PayFast-routed
        // portion — direct club entries bypass every fee.
        const clubFederation = clubViaPayFast * clubFee * rates.federationClubPct / 100;
        const clubPlatform = clubViaPayFast * clubFee * rates.platformClubPct / 100;

        return {
            federation: provincialFederation + clubFederation,
            platform: provincialPlatform + clubPlatform,
            gateway: (gatewayRevenue * rates.cardPct / 100 + gatewayPaid * rates.cardFixed) * (1 + rates.gatewayVatPct / 100),
            payout: gatewayPaid > 0 ? rates.payout : 0,
            gatewayPaid,
        };
    }
    const paymentTotal = (p) => p.federation + p.platform + p.gateway + p.payout;

    // Rich fee scenario for one direct-share value — SAPRF + Platform +
    // PayFast processing + payout + total, with that total as % of paid
    // entry revenue. Percentage is null when no paid revenue (UI shows "—").
    function feeScenario(mainPaid, clubPaid, mainFee, clubFee, direct, paidRevenue) {
        const p = paymentsFor(mainPaid, clubPaid, mainFee, clubFee, direct);
        const totalFees = p.federation + p.platform + p.gateway + p.payout;
        return {
            saprf: p.federation,
            platform: p.platform,
            processing: p.gateway,
            payout: p.payout,
            totalFees,
            percentOfPaidRevenue: paidRevenue > 0 ? totalFees / paidRevenue * 100 : null,
            // "Balance after fees, before other costs" per the brief.
            cashBalanceAfterFees: paidRevenue - totalFees,
        };
    }

    function minimumAttendance(fixedBalance, margin) {
        if (![fixedBalance, margin].every(Number.isFinite)) return null;
        if (fixedBalance + margin >= -1e-8) return 1;
        if (margin <= 0) return null;
        return Math.max(1, Math.ceil(-fixedBalance / margin - 1e-9));
    }
    function minimumFee(balanceAtZero, retainedPerRand, paid) {
        if (!paid) return null;
        if (balanceAtZero >= -1e-8) return 0;
        return retainedPerRand > 0
            ? Math.ceil(-balanceAtZero / retainedPerRand * 100 - 1e-8) / 100
            : null;
    }

    function calculate(profile, format) {
        if (!['actual', 'estimated'].includes(profile.basis)) return null;
        const attendance = attendanceFor(profile, format);
        if (!attendance) return null;
        const mainPaid = hasMain(profile, format) ? count(profile.paidMain) : 0;
        const clubPaid = hasClub(profile, format) ? count(profile.paidClub) : 0;
        const mainFee = total(profile.feeMain);
        const clubFee = total(profile.feeClub);
        if ((mainPaid && !mainFee) || (clubPaid && !clubFee)) return null;
        const paid = mainPaid + clubPaid;
        const gross = mainPaid * mainFee + clubPaid * clubFee;
        const cashSupport = total(profile.cashSponsor) + total(profile.otherIncome);
        const operating = costModel(Object.values(profile.expenses), format.days);
        // Fees are no longer MD-reported — zeroed out in the reported
        // cash balance so the deductions never double-count against
        // server-locked fees shown in the scenario panel.
        const deductions = { fixed: 0, perAttendee: 0, revenueRate: 0 };
        const operatingCashCost = lineCost(operating, attendance, gross);
        const reportedDeductions = 0;
        const cashCostBeforeCapex = operatingCashCost;
        const reportedCashBalance = gross + cashSupport - cashCostBeforeCapex;
        const rateBeforeFees = 1 - operating.revenueRate;
        const rateAfterReported = rateBeforeFees;
        const grossPerAttendee = gross / attendance;
        const fixedOperatingBalance = cashSupport - operating.fixed;
        const directShare = percent(profile.directShare);
        const allPayFast = paymentsFor(mainPaid, clubPaid, mainFee, clubFee, 0);
        const withDirect = paymentsFor(mainPaid, clubPaid, mainFee, clubFee, directShare);
        const withDirectTotal = paymentTotal(withDirect);
        const feeAtZero = paymentTotal(paymentsFor(mainPaid, clubPaid, 0, 0, directShare));
        const feeAtOne = paymentTotal(paymentsFor(mainPaid, clubPaid, 1, 1, directShare));
        const recoveryAtZero = fixedOperatingBalance - operating.perAttendee * attendance;
        const fees = {
            paidEntryRevenue: gross,
            paidEntries: paid,
            allPayFast: feeScenario(mainPaid, clubPaid, mainFee, clubFee, 0, gross),
            withDirect: hasClub(profile, format)
                ? feeScenario(mainPaid, clubPaid, mainFee, clubFee, directShare, gross)
                : null,
        };
        return {
            attendance, paid, free: attendance - paid,
            grossEntryRevenue: gross,
            averagePaidEntryFee: paid ? gross / paid : null,
            operatingCashCost, reportedDeductions, cashCostBeforeCapex,
            reportedCashBalance,
            cashBalanceAfterCapex: number(profile.capitalSpend) != null ? reportedCashBalance - total(profile.capitalSpend) : null,
            operatingCostPerAttendee: operatingCashCost / attendance,
            breakEvenFee: minimumFee(recoveryAtZero - deductions.fixed - deductions.perAttendee * attendance, paid * rateAfterReported, paid),
            breakEvenAttendance: minimumAttendance(
                fixedOperatingBalance - deductions.fixed,
                grossPerAttendee * rateAfterReported - operating.perAttendee - deductions.perAttendee,
            ),
            fees,
            scenario: {
                ...withDirect, totalDeductions: withDirectTotal,
                // Cash balance uses the MD's actual club-payment split
                // so the metric matches the "With your direct club
                // payments" row.
                cashBalance: gross + cashSupport - operatingCashCost - withDirectTotal,
                breakEvenFee: minimumFee(recoveryAtZero - feeAtZero, paid * rateBeforeFees - (feeAtOne - feeAtZero), paid),
                breakEvenAttendance: minimumAttendance(
                    fixedOperatingBalance - withDirect.payout,
                    grossPerAttendee * rateBeforeFees - operating.perAttendee - (withDirectTotal - withDirect.payout) / attendance,
                ),
            },
        };
    }

    // ── Renderers ───────────────────────────────────────────────────────

    function selectOptions(options, value) {
        return Object.entries(options).map(([key, label]) =>
            `<option value="${escapeHtml(key)}"${key === value ? ' selected' : ''}>${escapeHtml(label)}</option>`
        ).join('');
    }

    function field(label, path, value, settings = {}) {
        const { type = 'text', options, scope = 'profile', whole, max, wide, placeholder, required } = settings;
        const base = `data-scope="${scope}" data-path="${path}"`;
        let control;
        if (options) control = `<select ${base}${required ? ' required' : ''}>${selectOptions(options, value)}</select>`;
        else if (type === 'textarea') control = `<textarea maxlength="2500" ${base}>${escapeHtml(value)}</textarea>`;
        else {
            const limits = type === 'number'
                ? `min="0" step="${whole ? '1' : '0.01'}" ${max != null ? `max="${max}"` : ''}`
                : 'maxlength="180"';
            control = `<input type="${type}" ${limits} ${base}${required ? ' required' : ''} value="${escapeHtml(value)}"${placeholder ? ` placeholder="${escapeHtml(placeholder)}"` : ''}>`;
        }
        return `<label class="field${wide ? ' wide' : ''}"><span>${label}</span>${control}</label>`;
    }

    function renderRespondent() {
        const response = state.respondent;
        const input = (label, key, settings) => field(label, key, response[key], { scope: 'respondent', ...settings });
        const picked = Array.isArray(response.formats) ? response.formats : [];
        const formatBoxes = formats.map(format => `
            <label class="checkbox">
                <input type="checkbox" data-scope="respondent" data-path="formats" value="${escapeHtml(format.id)}"${picked.includes(format.id) ? ' checked' : ''}>
                <span>${escapeHtml(format.label)}</span>
            </label>`).join('');
        $('respondent').innerHTML = `
            <h2 id="respondent-title">Your details</h2>
            <p class="help">Enter your full name (first name and surname) and your club or organising group. These are required. SAPRF admins can see your answers.</p>
            <div class="fields">
                ${input('Your full name', 'name', { placeholder: 'First and last name', required: true })}
                ${input('Your club or organising group', 'organisation', { required: true })}
                ${input('Discipline', 'disciplines', { options: { '': 'Choose your discipline', ...disciplineLabels, both: 'Centrefire and rimfire' } })}
            </div>
            <fieldset class="format-picker">
                <legend>Which match formats do you host? (tick all that apply)</legend>
                <div class="checkbox-grid">${formatBoxes}</div>
                <p class="help">Only the formats you tick will show up in the survey. You can change this later.</p>
            </fieldset>
            <details class="extra"><summary>Notes for SAPRF (optional)</summary>
                <div class="fields">
                    ${input('Notes for SAPRF', 'notes', { type: 'textarea', wide: true })}
                </div>
            </details>`;
    }

    function profileStatus(profile, format) {
        if (profile.basis === 'na') return 'Not applicable';
        if (!profile.basis) return 'Not started';
        if (validation(profile, format).length) return 'In progress';
        return basisLabel(profile.basis);
    }

    function renderNav() {
        $('nav').innerHTML = [...selectedFormats(), { id: 'review', label: 'Review & submit' }].map(format => `
            <button type="button" data-nav="${format.id}"${currentFormat === format.id ? ' aria-current="page"' : ''}>
                ${escapeHtml(format.label)}
                <small>${format.id === 'review'
                    ? 'Submit the survey'
                    : activeDisciplines().map(code => `${activeDisciplines().length > 1 ? code + ' · ' : ''}${escapeHtml(profileStatus(state.profiles[format.id][code], format))}`).join('<br>')}</small>
            </button>`).join('');
    }

    function costInput(caption, label, path, value, step = '0.01', min = 0) {
        return `<label class="cost-field"><span class="mobile-caption" aria-hidden="true">${caption}</span>
            <input type="number" min="${min}" step="${step}" aria-label="${escapeHtml(label)}" data-path="${path}" value="${escapeHtml(value)}"></label>`;
    }

    // Paired slider + number box for percentage fields (gateway %, club
    // payments collected outside PayFast %). Both controls share the
    // same data-path so applyEdit() writes to one source of truth; a
    // small `.pct-pair` sibling-sync hook below keeps the two visually
    // in step without a full re-render on every drag tick.
    function percentSlider(label, path, value, { scope = 'profile', hint = '' } = {}) {
        const stored = value === '' || value == null ? '' : String(value);
        const sliderValue = stored === '' ? '0' : stored;
        return `<div class="pct-pair" role="group" aria-label="${escapeHtml(label)}">
            <input type="range" min="0" max="100" step="0.5" value="${escapeHtml(sliderValue)}"
                   data-scope="${scope}" data-path="${path}" aria-label="${escapeHtml(label + ' slider')}">
            <label class="pct-numbox">
                <input type="number" min="0" max="100" step="0.1"
                       value="${escapeHtml(stored)}"
                       data-scope="${scope}" data-path="${path}" aria-label="${escapeHtml(label + ' value')}">
                <span aria-hidden="true">%</span>
            </label>
            ${hint ? `<p class="pct-hint help">${escapeHtml(hint)}</p>` : ''}
        </div>`;
    }

    function sectionSlug(label) {
        return String(label || '').toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '');
    }

    function expenseGrid(names, collection, profile, sectionLabel = '') {
        const header = '<span class="col-label">Cost line</span><span class="col-label">Once-off (R)</span><span class="col-label">Per day (R)</span><span class="col-label">Per attendee (R)</span><span class="col-label col-total">Total (R)</span>';
        const rows = Object.entries(names).map(([key, label]) => {
            const path = collection + '.' + key;
            const record = profile[collection][key] || {};
            return `<div class="cost-row"><span>${escapeHtml(label)}</span>
                ${costInput('Once-off (R)', label + ' once-off cost', path + '.fixed', record.fixed)}
                ${costInput('Per day (R)', label + ' cost per day', path + '.daily', record.daily)}
                ${costInput('Per attendee (R)', label + ' cost per attendee', path + '.unit', record.unit)}
                <output id="cost-total-${collection}-${key}" class="cost-total" aria-label="${escapeHtml(label + ' total')}">—</output>
            </div>`;
        }).join('');
        const footerId = sectionLabel ? `section-total-${collection}-${sectionSlug(sectionLabel)}` : '';
        const footer = sectionLabel ? `<div class="cost-row cost-section-footer">
            <span class="cost-section-footer-label">Section total</span>
            <output id="${footerId}" class="cost-total section-total" aria-label="${escapeHtml(sectionLabel)} section total">—</output>
        </div>` : '';
        return `<div class="expense-grid">${header}${rows}${footer}</div>`;
    }

    function personnelGrid(expenses) {
        const header = '<span class="col-label">Cost line</span><span class="col-label">How many?</span><span class="col-label">Cost each (R)</span><span class="col-label">Paid days</span><span class="col-label">Total (R)</span>';
        return `<div class="expense-grid personnel-grid">${header}${Object.entries(personnelCosts).map(([key, label]) => {
            const path = 'expenses.' + key;
            const record = expenses[key] || {};
            return `<div class="cost-row"><span>${escapeHtml(label)}</span>
                ${costInput('How many?', label + ' quantity', path + '.quantity', record.quantity, '1')}
                ${costInput('Cost each (R)', label + ' cost each', path + '.unitPrice', record.unitPrice)}
                ${costInput('Paid days', label + ' paid days', path + '.paidDays', record.paidDays, '1', 1)}
                <output id="staff-total-${key}" aria-label="${escapeHtml(label)} total">${money(personnelAmount(record))}</output>
            </div>`;
        }).join('')}</div>`;
    }

    function renderProfile() {
        // Guard: the respondent hasn't picked a discipline yet, so there's
        // no profile to show. Nudge them back to the top.
        if (activeDisciplines().length === 0) {
            $('workspace').innerHTML = `<section class="panel">
                <h2 id="profile-title" tabindex="-1">Pick your discipline first</h2>
                <p class="help">Choose <b>Centrefire (PRS)</b>, <b>Rimfire (PR22)</b>, or both in the <b>Your details</b> section at the top of the page. Then come back to fill in this format.</p>
            </section>`;
            return;
        }
        const format = formats.find(item => item.id === currentFormat);
        const profile = currentProfile();
        const input = (label, key, settings) => field(label, key, profile[key], settings);
        const numeric = (label, key, settings) => input(label, key, { type: 'number', ...settings });
        const group = (title, id) => `<div class="fields">
            ${numeric('Paid ' + title.toLowerCase() + ' entries', 'paid' + id, { whole: true })}
            ${numeric(title + ' shooter entry fee on the day (R)', 'fee' + id)}
        </div>`;
        const profileChoices = activeDisciplines().length > 1
            ? `<div class="actions subnav">${activeDisciplines().map(code => `<button type="button" data-discipline="${code}" aria-pressed="${currentDiscipline === code}">${escapeHtml(disciplineLabels[code])}</button>`).join('')}</div>`
            : '';
        const sources = selectedFormats().flatMap(sourceFormat => activeDisciplines().flatMap(code => {
            const source = state.profiles[sourceFormat.id][code];
            return (sourceFormat.id !== format.id || code !== currentDiscipline) && ['actual', 'estimated'].includes(source.basis)
                ? [[sourceFormat.id + '/' + code, sourceFormat.label + ' · ' + code]] : [];
        }));
        const copy = sources.length ? `<details class="copy-box"><summary>Use costs from another match</summary>
            <div class="actions"><select id="copy-source" aria-label="Copy a cost profile">${selectOptions(Object.fromEntries(sources))}</select>
            <button type="button" id="copy-costs">Copy costs</button></div>
            <p class="help">Check the copied figures and change anything that differs for this match.</p>
        </details>` : '';
        const basic = `<section class="panel" aria-labelledby="profile-title">
            <div class="section-head"><h2 id="profile-title" tabindex="-1">${escapeHtml(format.label)}</h2><span class="muted">${format.days} ${format.days === 1 ? 'day' : 'days'}</span></div>
            ${profileChoices}
            <div class="fields">
                ${input('Which figures are you using?', 'basis', { options: { '': 'Choose an answer', actual: 'Actual figures from one match', estimated: 'Estimated figures for a typical match', na: 'Not applicable' } })}
                ${profile.basis && profile.basis !== 'na' && isProv(format) ? input('Event type', 'subtype', { options: { '': 'Choose a type', provincial: 'Provincial', club: 'Club', combined: 'Combined provincial / club' } }) : ''}
            </div>
            ${profile.basis === 'na' ? '<p class="help">This format will appear as not applicable in the submission.</p>' : ''}
            ${['actual', 'estimated'].includes(profile.basis) ? copy : ''}
        </section>`;
        if (!['actual', 'estimated'].includes(profile.basis)) {
            $('workspace').innerHTML = basic + nextButton(format);
            return;
        }
        $('workspace').innerHTML = `<div class="layout"><div>
            ${basic}
            <section class="panel">
                <h3>Shooters and entry fees</h3>
                <div class="fields">
                    ${input('Province', 'province', { options: Object.fromEntries([['', 'Choose a province'], ...provinces.map(p => [p, p])]) })}
                    ${numeric('Number of stages', 'stages', { whole: true })}
                </div>
                ${hasMain(profile, format) ? group(isProv(format) ? 'Provincial' : 'National', 'Main') : ''}
                ${hasClub(profile, format) ? group('Club', 'Club') : ''}
                <div class="fields">
                    ${numeric('Shooters who entered for free', 'free', { whole: true })}
                </div>
                <p class="help">Count each shooter once. If people paid different amounts for the same entry type, use the average fee.</p>
            </section>
            <section class="panel">
                <h3>What you paid</h3>
                <div class="fields">
                    ${input('Are all your costs entered?', 'costsCompleteness', { options: {
                        '': 'Choose an answer',
                        complete: 'Yes — every cost for this match is below',
                        incomplete: 'No — some are missing, I\u2019ll come back to add them',
                        none: 'There were no costs (free venue, donated prizes, volunteer staff)',
                    } })}
                </div>
                <p class="help">Blank cost lines count as unknown until you confirm here. The live totals show "provisional" until this is answered "Yes" or "There were no costs".</p>
                <p class="help">Open the groups that apply. For each cost, enter the full bill under <b>Once-off</b>, the daily amount under <b>Per day</b>, or the cost per person under <b>Per attendee</b>. Enter each amount once.</p>
                <p class="help">Use costs before cash sponsorship. Leave out donated items.${activeDisciplines().length > 1 ? ' If CF and PR22 shared a bill, split it between the two profiles.' : ''}</p>
                <details><summary>Personnel</summary>
                    <p class="help">Example: 4 range officers at R650 each for 2 days cost R5 200. Leave Paid days blank if you paid each person once.</p>
                    ${personnelGrid(profile.expenses)}
                </details>
                ${sections.map(([heading, names]) => `<details><summary>${escapeHtml(heading)}</summary>${expenseGrid(names, 'expenses', profile, heading)}</details>`).join('')}
                <p class="help"><b>SAPRF, Platform and PayFast fees are calculated for you</b> — open the "Worst-case payment fees" panel in the live totals on the right. They use R50 per paid entry for SAPRF and Platform and the locked PayFast card rate (3.2% + R2 per payment + 15% VAT, plus an R8,70 payout fee if anything settles through PayFast).</p>
            </section>
            <section class="panel">
                <h3>Money received</h3>
                <div class="fields">
                    ${numeric('Cash sponsorship received (R)', 'cashSponsor')}
                    ${numeric('Other money received (R)', 'otherIncome')}
                </div>
            </section>
            <section class="panel">
                <h3>Capital purchases for this match</h3>
                <p class="help">Enter things you bought for this match that will be used for many matches to come. Kept separate from operating costs so one-off purchases don't look like a loss on this match.</p>
                <div class="fields">
                    ${numeric('Props and gongs bought for this match (R)', 'capitalPropsGongs')}
                    ${numeric('Other capital purchases (R)', 'capitalSpend')}
                </div>
            </section>
            <section class="panel">
                <h3>Anything else?</h3>
                <div class="fields">${input('Notes about this match (optional)', 'observations', { type: 'textarea', wide: true })}</div>
            </section>
            <details class="panel">
                <summary><strong>The full cost picture (optional)</strong></summary>
                <p class="help">Helps SAPRF compare volunteer-run matches and paid matches on the same footing. All optional — fill in what you know.</p>
                <div class="fields">
                    ${numeric('Volunteer hours put into this match', 'volunteerHours')}
                    ${numeric('If you had to pay volunteers, R per hour you\u2019d use', 'volunteerRate')}
                    ${numeric('Estimated value of donated items (R)', 'donatedValue')}
                    ${numeric('Share of reusable equipment cost for this match (%)', 'reusableShare', { max: 100 })}
                </div>
                <p class="help">Reusable equipment share: if your steel + props cost R10 000 and you run 5 matches a year with them, each match carries ~20%. Rough estimate is fine.</p>
                <div class="fields">
                    ${input('What shooters got with their entry (lunch, water, swag, badges\u2026)', 'shooterReceived', { type: 'textarea', wide: true })}
                </div>
            </details>
            ${hasClub(profile, format) ? `<section class="panel">
                <h3>How did club shooters pay?</h3>
                ${percentSlider('Club payments collected outside PayFast (%)', 'directShare', profile.directShare)}
                <p class="help">Slide to 100 if you collected all club payments yourself. Leave it at 0 if all went through PayFast. This only changes the fee estimate.</p>
            </section>` : ''}
        </div><aside class="panel live" id="live" aria-label="Match totals"></aside></div>
        <div class="step-actions">${nextButton(format)}</div>`;
        renderLive();
        updateExpenseTotals();
    }

    function nextButton(format) {
        const nav = selectedFormats();
        const index = nav.findIndex(f => f.id === format.id);
        const anotherDiscipline = activeDisciplines()[activeDisciplines().indexOf(currentDiscipline) + 1];
        if (anotherDiscipline) {
            return `<button class="primary" type="button" data-discipline="${anotherDiscipline}">Continue to ${escapeHtml(disciplineLabels[anotherDiscipline])}</button>`;
        }
        const next = nav[index + 1]?.id || 'review';
        const nextLabel = nav[index + 1]?.label || 'review';
        return `<button class="primary" type="button" data-nav="${next}">Continue to ${escapeHtml(nextLabel)}</button>`;
    }

    // Walks every operating-expense section and refreshes the per-row
    // `<output class="cost-total">` and the per-section footer total.
    // Called once at the end of renderProfile() to paint the initial
    // values, then from applyEdit() on every profile-scope edit — cheap
    // enough (~18 DOM writes) that we don't need to debounce.
    function updateExpenseTotals() {
        const format = formats.find(item => item.id === currentFormat);
        if (!format) return;
        const profile = currentProfile();
        const attendance = attendanceFor(profile, format) || 0;
        const grids = sections.map(([label, names]) => ['expenses', label, names]);
        for (const [collection, sectionLabel, names] of grids) {
            let sectionTotal = 0;
            let sectionHasValue = false;
            for (const key of Object.keys(names)) {
                const record = profile[collection][key] || {};
                const parts = ['fixed', 'daily', 'unit'].map(p => record[p]);
                const anyEntered = parts.some(v => v !== '' && v != null);
                const fixed = number(record.fixed) ?? 0;
                const daily = number(record.daily) ?? 0;
                const unit = number(record.unit) ?? 0;
                const rowTotal = fixed + daily * format.days + unit * attendance;
                if (anyEntered) { sectionTotal += rowTotal; sectionHasValue = true; }
                const cell = $('cost-total-' + collection + '-' + key);
                if (cell) cell.textContent = anyEntered ? money(rowTotal) : '—';
            }
            const footer = $('section-total-' + collection + '-' + sectionSlug(sectionLabel));
            if (footer) footer.textContent = sectionHasValue ? money(sectionTotal) : '—';
        }
    }

    const metricRow = (label, value) => `<div class="metric"><span>${escapeHtml(label)}</span><span>${escapeHtml(value)}</span></div>`;
    const recovery = (value, formatter) => value == null ? 'Not attainable' : formatter(value);
    // Fee-scenario row: leading percentage line + rand amount under
    // it. The value is total fees (SAPRF + Platform + PayFast + payout)
    // as a percentage of total paid entry revenue. Shows a dash when
    // paid revenue is zero.
    const percentFormat = new Intl.NumberFormat('en-ZA', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
    const pctText = (value) => value == null ? '—' : percentFormat.format(value) + '%';
    const feeScenarioRow = (label, scenario) => `<div class="metric metric-stacked">
        <span>${escapeHtml(label)}</span>
        <span class="metric-stack">
            <strong>${escapeHtml(pctText(scenario.percentOfPaidRevenue))}</strong>
            <small>${escapeHtml(money(scenario.totalFees))}</small>
        </span>
    </div>`;
    function renderLive() {
        const format = formats.find(item => item.id === currentFormat);
        const profile = currentProfile();
        const result = calculate(profile, format);
        const attendance = attendanceFor(profile, format);
        const panel = $('live');
        if (!panel) return;
        const open = (id) => panel.querySelector('#' + id)?.open ? ' open' : '';
        const isProvisional = ['', 'incomplete'].includes(profile.costsCompleteness);
        panel.innerHTML = `<h3>Match totals</h3>${result ? `
            <div class="hero${isProvisional ? ' provisional' : ''}">
                <span>Left over before equipment purchases${result.reportedCashBalance < 0 ? ' · loss' : ''}${isProvisional ? ' · provisional' : ''}</span>
                <strong class="${result.reportedCashBalance < 0 ? 'negative' : ''}">${money(result.reportedCashBalance)}</strong>
                ${isProvisional ? '<p class="provisional-tag">Costs incomplete — answer "Are all your costs entered?" to lock in this balance.</p>' : ''}
            </div>
            <p class="help">Totals use what you've entered.</p>
            ${metricRow('Attendance', result.attendance + ' · ' + result.paid + ' paid / ' + result.free + ' free')}
            ${metricRow('Entry fees collected', money(result.grossEntryRevenue))}
            ${metricRow('Cost to run the match', money(result.operatingCashCost))}
            <details class="extra" id="live-costs"${open('live-costs')}><summary>More about your costs</summary>
                ${metricRow('Cost per attendee', money(result.operatingCostPerAttendee))}
                ${metricRow('SAPRF, platform and payment fees paid', money(result.reportedDeductions))}
                ${metricRow('Cash sponsorship and other income', money(total(profile.cashSponsor) + total(profile.otherIncome)))}
                ${metricRow('Left over after equipment purchases', money(result.cashBalanceAfterCapex))}
            </details>
            <details id="live-break-even"${open('live-break-even')}><summary>What would it take to break even?</summary>
                ${metricRow('Cash break-even fee', recovery(result.breakEvenFee, money))}
                ${metricRow('Cash break-even attendance', result.breakEvenAttendance == null ? 'Not attainable' : String(result.breakEvenAttendance))}
                <p class="help">Keeps the same mix of paid and free shooters and the same once-off and daily bills.</p>
            </details>
            <details id="live-scenario"${open('live-scenario')}><summary>Worst-case payment fees</summary>
                <p class="help">Locked rates. <b>Provincial:</b> R50 SAPRF + R50 Platform + PayFast per entry. <b>Club via PayFast:</b> 3% SAPRF + 3% Platform of the club fee + PayFast. <b>Club self-managed (direct):</b> no fees at all — the club handles the money, nothing routes through SAPRF or the platform. PayFast is 3,2% + R2 per payment × 15% VAT, plus an R8,70 payout fee once if anything settles through PayFast. Free entries pay nothing.</p>
                ${metricRow('SAPRF', money((result.fees.withDirect || result.fees.allPayFast).saprf))}
                ${metricRow('Platform', money((result.fees.withDirect || result.fees.allPayFast).platform))}
                ${metricRow('PayFast processing', money((result.fees.withDirect || result.fees.allPayFast).processing))}
                ${metricRow('PayFast payout', money((result.fees.withDirect || result.fees.allPayFast).payout))}
                ${feeScenarioRow('All paid entries through PayFast', result.fees.allPayFast)}
                ${result.fees.withDirect ? feeScenarioRow('With your direct club payments', result.fees.withDirect) : ''}
                ${metricRow('Cash balance after fees', money((result.fees.withDirect || result.fees.allPayFast).cashBalanceAfterFees))}
                ${metricRow('Scenario break-even fee', recovery(result.scenario.breakEvenFee, money))}
                ${metricRow('Scenario break-even attendance', result.scenario.breakEvenAttendance == null ? 'Not attainable' : String(result.scenario.breakEvenAttendance))}
            </details>
        ` : `
            ${metricRow('Attendance', attendance ?? '—')}
            <p class="help">Enter paid and free attendee counts and the fees charged to see match totals.</p>
        `}`;
    }

    // ── Review & submit ─────────────────────────────────────────────────

    function allProfiles() {
        return selectedFormats().flatMap(format => activeDisciplines().map(code => ({ format, code, profile: state.profiles[format.id][code] })));
    }

    // Issue messages that actually prevent submission. Mirrors the
    // server's MatchDirectorCostCalculator::BLOCKER_PATTERNS — keep
    // in sync. Blank cost lines / missing counts are warnings, not
    // blockers.
    const blockerPatterns = [
        'Enter your full name',
        'Enter your club or organising group',
        'Pick your discipline',
        'Pick at least one match format',
        'must be a non-negative number',
        'percentage cost line must be 100% or less',
        'Enter a direct club payment share from 0 to 100',
    ];

    function isBlockerIssue(issue) {
        const message = typeof issue === 'string' ? issue : (issue && issue.message) || '';
        return blockerPatterns.some(pattern => message.includes(pattern));
    }

    function responseIssues() {
        const issues = [];
        const respondent = state.respondent;
        if (!respondent.name?.trim()) issues.push({ scope: 'respondent', message: 'Enter your full name.' });
        else if (!hasAtLeastTwoWords(respondent.name)) issues.push({ scope: 'respondent', message: 'Enter your full name — first name and surname.' });
        if (!respondent.organisation?.trim()) issues.push({ scope: 'respondent', message: 'Enter your club or organising group.' });
        if (!['CF', 'PR22', 'both'].includes(respondent.disciplines)) {
            issues.push({ scope: 'respondent', message: 'Pick your discipline — Centrefire (PRS), Rimfire (PR22), or both.' });
        }

        if (selectedFormats().length === 0) {
            issues.push({ scope: 'respondent', message: 'Pick at least one match format you host.' });
            return issues;
        }

        let anyAnswered = false;
        for (const { format, code, profile } of allProfiles()) {
            if (['actual', 'estimated', 'na'].includes(profile.basis)) anyAnswered = true;
            for (const message of validation(profile, format)) {
                issues.push({ format, code, message });
            }
        }
        if (!anyAnswered) issues.push({ scope: 'overall', message: 'Answer at least one match type before submitting.' });
        return issues;
    }

    function renderReview() {
        const issues = responseIssues();
        // Split issues into blockers (actually prevent submit) vs
        // warnings (missing numbers, blank cost rows). The Submit
        // button stays enabled unless there's a blocker.
        const blockerIssues = issues.filter(isBlockerIssue);
        const warningIssues = issues.filter(issue => !isBlockerIssue(issue));
        const pending = allProfiles()
            .map(({ format, code, profile }) => ({ format, code, messages: validation(profile, format) }))
            .filter(item => item.messages.length);
        const notStarted = allProfiles()
            .filter(({ profile }) => !profile.basis);
        const provisional = allProfiles()
            .filter(({ profile }) => ['actual', 'estimated'].includes(profile.basis)
                && profile.costsCompleteness === 'incomplete');
        const respondentBlockers = blockerIssues.filter(issue => issue.scope === 'respondent' || issue.scope === 'overall');
        const warningCount = warningIssues.length;

        $('workspace').innerHTML = `
            <section class="panel">
                <h2 id="profile-title" tabindex="-1">Review &amp; submit</h2>
                <p class="help">Review the sections below. When you're ready, hit Submit — your answers will be saved to SAPRF.</p>
                ${respondentBlockers.length ? `<div class="notice error">${respondentBlockers.map(issue => `<div>${escapeHtml(issue.message)}</div>`).join('')}</div>` : ''}
                ${warningCount && !respondentBlockers.length ? `<div class="notice warning">
                    <strong>${warningCount} thing${warningCount === 1 ? '' : 's'} look${warningCount === 1 ? 's' : ''} incomplete</strong> —
                    you can still submit, or go back and fill them in. SAPRF will see which parts were left blank.
                </div>` : ''}
                ${notStarted.length ? `<div class="notice">You can submit now and come back later. These formats aren't started yet and will be skipped:
                    <ul>${notStarted.map(({ format, code }) => `<li>${escapeHtml(format.label)}${activeDisciplines().length > 1 ? ' · ' + escapeHtml(code) : ''}</li>`).join('')}</ul>
                </div>` : ''}
                ${provisional.length ? `<div class="notice warning">Costs incomplete for ${provisional.map(({ format, code }) => escapeHtml(format.label) + (activeDisciplines().length > 1 ? ' · ' + escapeHtml(code) : '')).join(', ')}. The cash balance stored on this response will be marked <strong>provisional</strong> so SAPRF knows not to include it in match-cost averages until you come back and complete it.</div>` : ''}
                <div class="actions">
                    <button type="button" class="primary" id="md-submit" ${alreadySubmitted ? '' : ''}>${alreadySubmitted ? 'Resubmit survey' : 'Submit survey'}</button>
                    <span id="md-submit-status" class="save-status" role="status"></span>
                </div>
                ${pending.map(({ format, code, messages }) => `<details class="extra"><summary>${escapeHtml(format.label)} · ${code} · ${messages.length} to check</summary>
                    <ul>${messages.map(m => `<li>${escapeHtml(m)}</li>`).join('')}</ul>
                    <button type="button" data-nav="${format.id}" data-code="${code}">Go to ${escapeHtml(format.label)}</button></details>`).join('')}
            </section>
            ${activeDisciplines().map(code => `<section class="panel"><h3>${escapeHtml(disciplineLabels[code])}</h3>
                ${reviewTable(code)}</section>`).join('')}
        `;
    }

    function reviewTable(code) {
        const cols = selectedFormats();
        if (cols.length === 0) {
            return '<p class="help">Pick at least one match format above to see the review.</p>';
        }
        const rows = [
            ['Response', cols.map(f => profileStatus(state.profiles[f.id][code], f))],
            ['Province', cols.map(f => state.profiles[f.id][code].province || '—')],
            ['Attendance', cols.map(f => {
                const r = calculate(state.profiles[f.id][code], f);
                return r ? String(r.attendance) : '—';
            })],
            ['Entry fees', cols.map(f => {
                const r = calculate(state.profiles[f.id][code], f);
                return r ? money(r.grossEntryRevenue) : '—';
            })],
            ['Cost to run', cols.map(f => {
                const r = calculate(state.profiles[f.id][code], f);
                return r ? money(r.operatingCashCost) : '—';
            })],
            ['Cash balance', cols.map(f => {
                const r = calculate(state.profiles[f.id][code], f);
                const costsCompleteness = state.profiles[f.id][code].costsCompleteness || '';
                const provisional = r && ['', 'incomplete'].includes(costsCompleteness);
                return r ? money(r.reportedCashBalance) + (provisional ? ' (provisional)' : '') : '—';
            })],
            ['Costs', cols.map(f => completenessLabel(state.profiles[f.id][code]))],
        ];
        const table = `<div class="scroll review-table-wrap"><table class="comparison"><thead><tr><th>Measure</th>${cols.map(f => `<th>${escapeHtml(f.label)}</th>`).join('')}</tr></thead>
            <tbody>${rows.map(([label, values]) => `<tr><th scope="row">${escapeHtml(label)}</th>${values.map(v => `<td>${escapeHtml(v)}</td>`).join('')}</tr>`).join('')}</tbody></table></div>`;
        return table + reviewCards(code, cols);
    }

    function completenessLabel(profile) {
        if (profile.basis === 'na' || !profile.basis) return '—';
        return ({
            complete: 'Complete',
            incomplete: 'Incomplete',
            none: 'No costs (free venue / donated)',
        })[profile.costsCompleteness] || 'Not answered';
    }

    // Mobile-first alternative to the review table. At ≤640px the table
    // would horizontal-scroll because 3 formats × 4 columns don't fit in
    // 360px; cards stack vertically and let MDs expand each format.
    // For combined events, both main (provincial / national) and club
    // paid counts + fees are shown separately so the MD can spot a typo.
    function reviewCards(code, cols) {
        return `<div class="review-cards">${cols.map(format => {
            const profile = state.profiles[format.id][code];
            const r = calculate(profile, format);
            const status = profileStatus(profile, format);
            const isCombined = profile.subtype === 'combined';
            const items = [
                ['Response', status],
                ['Province', profile.province || '—'],
            ];
            if (r) {
                items.push(['Attendance', r.attendance + ' (' + r.paid + ' paid, ' + r.free + ' free)']);
                if (isCombined || (hasMain(profile, format) && number(profile.paidMain) !== null)) {
                    const label = isProv(format) ? 'Provincial paid' : 'National paid';
                    items.push([label, (count(profile.paidMain) ?? 0) + ' @ ' + money(number(profile.feeMain) ?? 0)]);
                }
                if (isCombined || (hasClub(profile, format) && number(profile.paidClub) !== null)) {
                    items.push(['Club paid', (count(profile.paidClub) ?? 0) + ' @ ' + money(number(profile.feeClub) ?? 0)]);
                }
                items.push(['Entry fees', money(r.grossEntryRevenue)]);
                items.push(['Cost to run', money(r.operatingCashCost)]);
                const costsCompleteness = profile.costsCompleteness || '';
                const provisional = ['', 'incomplete'].includes(costsCompleteness);
                items.push(['Cash balance', money(r.reportedCashBalance) + (provisional ? ' (provisional)' : '')]);
            }
            items.push(['Costs', completenessLabel(profile)]);
            return `<article class="review-card">
                <header>
                    <h4>${escapeHtml(format.label)}</h4>
                    <span class="status">${escapeHtml(status)}</span>
                </header>
                <dl>${items.map(([k, v]) => `<dt>${escapeHtml(k)}</dt><dd>${escapeHtml(v)}</dd>`).join('')}</dl>
                <button type="button" class="link" data-nav="${format.id}" data-code="${code}">Open ${escapeHtml(format.label)}</button>
            </article>`;
        }).join('')}</div>`;
    }

    // ── Dispatchers ─────────────────────────────────────────────────────

    function renderPage() {
        if (currentFormat === 'review') renderReview();
        else renderProfile();
        renderNav();
    }

    function navigate(destination, code) {
        const formatChanged = currentFormat !== destination;
        currentFormat = destination;
        if (code || formatChanged) currentDiscipline = code || activeDisciplines()[0];
        feedback('');
        renderPage();
        const title = $('profile-title');
        if (title) {
            title.focus();
            title.scrollIntoView({ block: 'start' });
        }
    }

    function copyCosts() {
        const [sourceFormat, code] = $('copy-source').value.split('/');
        const source = state.profiles[sourceFormat][code];
        const target = currentProfile();
        const keys = ['expenses', 'deductions', 'capitalSpend'];
        const hasCosts = Object.keys(target.expenses).length || Object.keys(target.deductions).length || target.capitalSpend !== '';
        if (hasCosts && !window.confirm('Replace the existing cost entries in this profile with the selected profile\u2019s costs?')) return;
        for (const key of keys) target[key] = JSON.parse(JSON.stringify(source[key]));
        scheduleAutosave();
        renderPage();
        feedback('Costs copied. Review them and change anything that differs for this match.', true);
    }

    function applyEdit(event) {
        const control = event.target.closest('[data-path]');
        if (!control) return;
        const key = control.dataset.path;
        const target = control.dataset.scope === 'respondent' ? state.respondent : currentProfile();

        // Special case: the "which formats do you host?" checkbox group.
        // Each checkbox shares data-path="formats" and writes into the
        // respondent.formats array.
        if (key === 'formats' && control.type === 'checkbox') {
            const value = control.value;
            const list = Array.isArray(target.formats) ? target.formats.slice() : [];
            if (control.checked && !list.includes(value)) list.push(value);
            if (!control.checked) {
                const idx = list.indexOf(value);
                if (idx !== -1) list.splice(idx, 1);
            }
            target.formats = list;
            scheduleAutosave();
            // If the currently-open format tab just got unticked, jump to
            // the first remaining format, or to Review if the MD cleared
            // everything.
            const picked = selectedFormats();
            if (!picked.some(f => f.id === currentFormat) && currentFormat !== 'review') {
                currentFormat = picked[0]?.id || 'review';
            }
            // Auto-navigate to the newly-ticked format when the MD picks
            // their first format from the review screen — otherwise they'd
            // tick a box and nothing visibly happens.
            if (control.checked && currentFormat === 'review' && picked.length) {
                currentFormat = value;
            }
            renderPage();
            return;
        }

        const parts = key.split('.');
        const last = parts.pop();
        let container = target;
        for (const part of parts) container = container[part] ??= {};
        if (control.validity.badInput) container[last] = 'invalid';
        else container[last] = control.value;

        // Paired slider + number box: when one moves, mirror the value
        // into the other so the UI stays coherent while dragging.
        const pair = control.closest('.pct-pair');
        if (pair) {
            const selector = `[data-path="${key.replace(/"/g, '\\"')}"]`;
            for (const partner of pair.querySelectorAll(selector)) {
                if (partner !== control) partner.value = control.value;
            }
        }

        if (key.startsWith('expenses.') && ['quantity', 'unitPrice', 'paidDays'].includes(last)) {
            const staffKey = parts[1];
            const el = $('staff-total-' + staffKey);
            if (el) el.textContent = money(personnelAmount(container));
        }

        scheduleAutosave();
        if (key === 'disciplines') {
            currentDiscipline = activeDisciplines()[0];
            renderPage();
            return;
        }
        if (key === 'basis' || key === 'subtype') {
            const scroll = window.scrollY;
            renderPage();
            $('workspace').querySelector(`[data-path="${key}"]`)?.focus({ preventScroll: true });
            window.scrollTo(0, scroll);
            return;
        }
        if (target !== state.respondent) {
            renderNav();
            if ($('live')) renderLive();
            updateExpenseTotals();
        }
    }

    function scheduleAutosave() {
        clearTimeout(autosaveTimer);
        announceSaveStatus('Saving draft…');
        autosaveTimer = setTimeout(doAutosave, 400);
    }

    async function doAutosave() {
        clearTimeout(autosaveTimer);
        autosaveTimer = undefined;
        if (!endpoints.autosave) return;
        autosavePending = (async () => {
            try {
                const response = await fetch(endpoints.autosave, {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': csrf,
                    },
                    credentials: 'same-origin',
                    body: JSON.stringify({ payload: state }),
                });
                if (response.status === 423) {
                    announceSaveStatus('Survey closed — draft not saved');
                    return;
                }
                if (!response.ok) {
                    announceSaveStatus('Draft not saved — will retry');
                    return;
                }
                announceSaveStatus('Draft saved');
            } catch (err) {
                announceSaveStatus('Offline — draft not saved');
            }
        })();
    }

    async function submitSurvey() {
        if (submitInFlight) return;
        // Only true blockers (missing name/org/format, negatives, bad
        // percentages) stop the submit. Blank cost rows and missing
        // counts go through as warnings — the server records them on
        // the row so SAPRF can see what wasn't filled in.
        const blockers = responseIssues().filter(isBlockerIssue);
        if (blockers.length > 0) {
            feedback('Fix the ' + blockers.length + ' thing' + (blockers.length === 1 ? '' : 's') + ' listed and try again.', true);
            renderReview();
            return;
        }
        submitInFlight = true;
        const button = $('md-submit');
        if (button) {
            button.disabled = true;
            button.textContent = 'Submitting…';
        }
        feedback('');

        // Make sure the final draft state is on the server first so the
        // server knows which draft row to upgrade to a submission.
        await doAutosave();
        await autosavePending;

        try {
            const response = await fetch(endpoints.submit, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrf,
                },
                credentials: 'same-origin',
                body: JSON.stringify({ payload: state, submission_uuid: submissionUuid }),
            });
            const data = await response.json().catch(() => ({}));
            if (response.ok && data.ok) {
                try { sessionStorage.removeItem(submissionKey); } catch (_) {}
                window.location.href = data.redirect || endpoints.thanks;
                return;
            }
            if (response.status === 423) {
                feedback(data.message || 'The survey has closed.', true);
            } else if (response.status === 409) {
                feedback(data.message || 'This response has already been submitted from another device.', true);
            } else if (response.status === 429) {
                feedback(data.message || 'Too many submissions — try again shortly.', true);
            } else if (Array.isArray(data.issues) && data.issues.length) {
                feedback('Please check:\n• ' + data.issues.join('\n• '), true);
            } else {
                feedback(data.message || 'Submit failed. Try again.', true);
            }
        } catch (err) {
            feedback('Network error — your draft is saved. Please try again.', true);
        } finally {
            submitInFlight = false;
            if (button) {
                button.disabled = false;
                button.textContent = alreadySubmitted ? 'Resubmit survey' : 'Submit survey';
            }
        }
    }

    function feedback(message, focus = false) {
        const el = $('feedback');
        el.textContent = message;
        el.className = message ? 'notice error' : 'notice';
        if (focus && message) el.focus();
    }

    function announceSaveStatus(message) {
        const el = $('md-save-status');
        if (el) el.textContent = message;
    }

    // ── Event wiring ────────────────────────────────────────────────────

    host.addEventListener('input', (event) => {
        if (!(event.target instanceof HTMLSelectElement)) applyEdit(event);
    });
    host.addEventListener('change', (event) => {
        if (event.target instanceof HTMLSelectElement) applyEdit(event);
    });
    host.addEventListener('click', (event) => {
        const button = event.target.closest('button');
        if (!button) return;
        if (button.dataset.nav) navigate(button.dataset.nav, button.dataset.code);
        else if (button.dataset.discipline) navigate(currentFormat, button.dataset.discipline);
        else if (button.id === 'copy-costs') copyCosts();
        else if (button.id === 'md-submit') submitSurvey();
    });
    window.addEventListener('pagehide', () => {
        if (autosaveTimer) doAutosave();
    });

    // First paint — all `const` helpers above are now initialised, so
    // renderPage() can safely reach currentProfile / isProv / hasMain
    // without a TDZ error.
    renderRespondent();
    renderPage();
    announceSaveStatus(alreadySubmitted
        ? 'Submitted · you can edit and resubmit'
        : 'Autosave on');
}
