export const WEEK_DAYS = [
    'Sunday',
    'Monday',
    'Tuesday',
    'Wednesday',
    'Thursday',
    'Friday',
    'Saturday',
];

export function normalizeDateOnly(value) {
    if (!value) return '';
    return String(value).slice(0, 10);
}

/**
 * Resolve default weekly off days for a branch (Company) using shared Attendance settings:
 * Branch `weekly_off_days` > Branch Attendance Setting `weekend_days` > Global Attendance Setting `weekend_days`.
 */
export function getCompanyDefaultWeeklyOffDays(company, appSettings = {}) {
    if (company && Array.isArray(company.weekly_off_days) && company.weekly_off_days.length > 0) {
        return {
            days: Array.from(new Set(company.weekly_off_days.filter(Boolean))),
            source: 'branch',
        };
    }

    const companyId = company?.id ? String(company.id) : null;
    const branchMap = appSettings?.branch_weekend_days || {};
    if (companyId && Object.prototype.hasOwnProperty.call(branchMap, companyId)) {
        const branchSettingDays = Array.isArray(branchMap[companyId]) ? branchMap[companyId] : [];
        return {
            days: Array.from(new Set(branchSettingDays.filter(Boolean))),
            source: 'branch_setting',
        };
    }

    const globalDays = appSettings?.global_weekend_days ?? appSettings?.weekend_days ?? [];
    if (Array.isArray(globalDays) && globalDays.length > 0) {
        return {
            days: Array.from(new Set(globalDays.filter(Boolean))),
            source: 'global_setting',
        };
    }

    return { days: [], source: 'none' };
}

/**
 * Resolve active weekly off metadata for an employee on a given YYYY-MM-DD date.
 * Priority:
 *   1. Staff-wise rows sharing latest effective_date <= dateStr
 *   2. Branch `weekly_off_days`
 *   3. Branch Attendance Setting `weekend_days`
 *   4. Global Attendance Setting `weekend_days`
 */
export function getEmployeeWeeklyOffInfo(employee, dateStr, appSettings = {}) {
    const targetDate = normalizeDateOnly(dateStr) || new Date().toLocaleDateString('en-CA');
    if (!employee) {
        return { days: [], source: 'none', effectiveDate: null, upcomingOverrides: [] };
    }

    const staffOffs = employee.weekly_offs || employee.weeklyOffs || [];
    const normalizedStaff = Array.isArray(staffOffs)
        ? staffOffs
            .map((w) => ({
                day: w.weekly_off_day,
                effectiveDate: normalizeDateOnly(w.effective_date),
            }))
            .filter((w) => w.effectiveDate && w.day)
        : [];

    const upcomingOverrides = [];
    if (normalizedStaff.length > 0) {
        const future = normalizedStaff.filter((w) => w.effectiveDate > targetDate);
        if (future.length > 0) {
            const grouped = future.reduce((acc, item) => {
                if (!acc[item.effectiveDate]) acc[item.effectiveDate] = [];
                if (!acc[item.effectiveDate].includes(item.day)) acc[item.effectiveDate].push(item.day);
                return acc;
            }, {});
            Object.keys(grouped)
                .sort()
                .forEach((d) => upcomingOverrides.push({ effectiveDate: d, days: grouped[d] }));
        }

        const eligible = normalizedStaff.filter((w) => w.effectiveDate <= targetDate);
        if (eligible.length > 0) {
            const latestDate = eligible.reduce(
                (max, item) => (item.effectiveDate > max ? item.effectiveDate : max),
                eligible[0].effectiveDate,
            );
            const activeDays = Array.from(
                new Set(eligible.filter((item) => item.effectiveDate === latestDate).map((item) => item.day)),
            );
            return {
                days: activeDays,
                source: 'staff',
                effectiveDate: latestDate,
                upcomingOverrides,
            };
        }
    }

    const fallback = getCompanyDefaultWeeklyOffDays(employee.company, appSettings);
    return {
        days: fallback.days,
        source: fallback.source,
        effectiveDate: null,
        upcomingOverrides,
    };
}

/**
 * Resolve all active weekly off day names for an employee on a given YYYY-MM-DD date.
 */
export function getEmployeeWeeklyOffDays(employee, dateStr, appSettings = {}) {
    return getEmployeeWeeklyOffInfo(employee, dateStr, appSettings).days;
}

/**
 * Return a synthetic employee object reflecting a staged weekly off change before saving.
 * stagedOverride shape: { mode: 'upsert_date'|'replace_all'|'clear_to_default', days: string[], effectiveDate: string }
 */
export function applyStagedWeeklyOffToEmployee(employee, stagedOverride) {
    if (!employee || !stagedOverride) return employee;

    const existing = Array.isArray(employee.weekly_offs || employee.weeklyOffs)
        ? [...(employee.weekly_offs || employee.weeklyOffs)]
        : [];
    const effDate = normalizeDateOnly(stagedOverride.effectiveDate);

    let nextOffs = existing;
    if (stagedOverride.mode === 'clear_to_default') {
        nextOffs = [];
    } else if (stagedOverride.mode === 'replace_all') {
        nextOffs = (stagedOverride.days || []).map((day) => ({
            weekly_off_day: day,
            effective_date: effDate,
        }));
    } else if (effDate) {
        const kept = existing.filter((w) => normalizeDateOnly(w.effective_date) !== effDate);
        const added = (stagedOverride.days || []).map((day) => ({
            weekly_off_day: day,
            effective_date: effDate,
        }));
        nextOffs = [...kept, ...added];
    }

    return {
        ...employee,
        weekly_offs: nextOffs,
        weeklyOffs: nextOffs,
    };
}

/**
 * Determine whether a specific date is a weekly off for an employee (supports 4-tier hierarchy + multi-day offs).
 */
export function isEmployeeWeeklyOff(employee, dateStr, dayNameOverride = null, appSettings = {}) {
    if (!employee || !dateStr) return false;

    let dayName = dayNameOverride;
    if (!dayName) {
        const parsed = new Date(`${normalizeDateOnly(dateStr)}T00:00:00`);
        if (Number.isNaN(parsed.getTime())) return false;
        dayName = parsed.toLocaleDateString('en-US', { weekday: 'long' });
    }

    return getEmployeeWeeklyOffDays(employee, dateStr, appSettings).includes(dayName);
}
