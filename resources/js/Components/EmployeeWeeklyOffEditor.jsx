import React, { useMemo, useState } from 'react';
import {
    WEEK_DAYS,
    getCompanyDefaultWeeklyOffDays,
    normalizeDateOnly,
} from '@/helpers/weeklyOff';
import {
    FiAlertTriangle,
    FiCalendar,
    FiCheck,
    FiInfo,
    FiTrash2,
} from 'react-icons/fi';

const SOURCE_LABELS = {
    branch: 'Branch Weekly Off',
    branch_setting: 'Branch Attendance Settings',
    global_setting: 'Global Attendance Settings',
    none: 'No default configured',
};

export default function EmployeeWeeklyOffEditor({
    weeklyOffs = [],
    onChange,
    selectedCompany = null,
    appSettings = {},
    errors = {},
}) {
    const todayStr = new Date().toLocaleDateString('en-CA');
    const [pendingClearConfirm, setPendingClearConfirm] = useState(false);

    const inheritedDefault = useMemo(
        () => getCompanyDefaultWeeklyOffDays(selectedCompany, appSettings),
        [selectedCompany, appSettings],
    );

    const groupedEntries = useMemo(() => {
        const grouped = {};
        (weeklyOffs || []).forEach((off, idx) => {
            const effDate = normalizeDateOnly(off.effective_date) || 'Unscheduled';
            if (!grouped[effDate]) {
                grouped[effDate] = [];
            }
            grouped[effDate].push({ ...off, _index: idx });
        });

        return Object.keys(grouped)
            .sort()
            .reverse()
            .map((date) => ({
                effectiveDate: date,
                rows: grouped[date],
            }));
    }, [weeklyOffs]);

    const activeDate = useMemo(() => {
        const eligible = groupedEntries
            .filter((g) => g.effectiveDate !== 'Unscheduled' && g.effectiveDate <= todayStr)
            .map((g) => g.effectiveDate);
        return eligible.length > 0 ? eligible[0] : null;
    }, [groupedEntries, todayStr]);

    const [effectiveDate, setEffectiveDate] = useState(() => {
        if (activeDate) return activeDate;
        if (groupedEntries.length > 0 && groupedEntries[0].effectiveDate !== 'Unscheduled') {
            return groupedEntries[0].effectiveDate;
        }
        return todayStr;
    });

    const selectedDaysForDate = useMemo(() => {
        if (!effectiveDate) return [];
        const days = (weeklyOffs || [])
            .filter((w) => normalizeDateOnly(w.effective_date) === effectiveDate)
            .map((w) => w.weekly_off_day)
            .filter(Boolean);
        return WEEK_DAYS.filter((d) => days.includes(d));
    }, [weeklyOffs, effectiveDate]);

    const hasNewerThanChosen = useMemo(
        () => Boolean(effectiveDate && (weeklyOffs || []).some((w) => {
            const d = normalizeDateOnly(w.effective_date);
            return d && d > effectiveDate;
        })),
        [weeklyOffs, effectiveDate],
    );

    const weeklyOffErrorMessages = useMemo(() => {
        if (!errors || typeof errors !== 'object') return [];
        return Object.entries(errors)
            .filter(([key]) => key === 'weekly_offs' || key.startsWith('weekly_offs.'))
            .map(([, val]) => val)
            .filter(Boolean);
    }, [errors]);

    const syncDaysForEffectiveDate = (nextDays, targetDate = effectiveDate) => {
            if (!targetDate) return;

            const remainingRows = (weeklyOffs || []).filter(
                (w) => normalizeDateOnly(w.effective_date) !== targetDate,
            );
            const orderedDays = WEEK_DAYS.filter((d) => nextDays.includes(d));
            const nextRowsForDate = orderedDays.map((day) => ({
                weekly_off_day: day,
                effective_date: targetDate,
            }));

            onChange([...remainingRows, ...nextRowsForDate]);
        };

            const toggleDay = (day) => {
                if (!effectiveDate) return;
                const exists = selectedDaysForDate.includes(day);
                const nextDays = exists
                    ? selectedDaysForDate.filter((d) => d !== day)
                    : [...selectedDaysForDate, day];
                syncDaysForEffectiveDate(nextDays);
            };

            const applyPreset = (presetDays) => {
                if (!effectiveDate) return;
                syncDaysForEffectiveDate(presetDays);
            };

            const handleRemoveIndex = (indexToRemove) => {
                onChange((weeklyOffs || []).filter((_, i) => i !== indexToRemove));
            };

            const handleClearAll = () => {
                onChange([]);
                setPendingClearConfirm(false);
            };

            return (
                <div className="bg-white rounded-2xl p-6 sm:p-8 border border-slate-200/80 shadow-sm space-y-5">
                    <div className="flex flex-wrap items-center justify-between gap-3 pb-4 border-b border-slate-100">
                        <div className="flex items-center gap-3">
                                <div className="p-2.5 bg-primary-light text-primary rounded-xl">
                                    <FiCalendar className="w-5 h-5" />
                                </div>
                                <div>
                                    <h3 className="text-base font-bold text-slate-900">Custom Staff Weekly Offs</h3>
                                    <p className="text-xs text-slate-500">
                                        Overrides Branch and Attendance Settings defaults for this employee starting from each effective date.
                                    </p>
                                </div>
                            </div>
                            {weeklyOffs.length > 0 && (
                                pendingClearConfirm ? (
                                    <div className="flex items-center gap-2 bg-rose-50 border border-rose-200 rounded-lg px-2.5 py-1.5 text-xs">
                                        <span className="text-rose-800 font-medium">Remove all custom overrides?</span>
                                        <button
                                            type="button"
                                            onClick={handleClearAll}
                                            className="px-2 py-0.5 bg-rose-600 hover:bg-rose-700 text-white rounded font-semibold"
                                        >
                                            Yes, Clear
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() => setPendingClearConfirm(false)}
                                            className="px-2 py-0.5 bg-white text-slate-600 border border-slate-200 rounded font-medium hover:bg-slate-50"
                                        >
                                            Cancel
                                        </button>
                                    </div>
                                ) : (
                                    <button
                                        type="button"
                                        onClick={() => setPendingClearConfirm(true)}
                                        className="inline-flex items-center gap-1.5 px-3 py-1.5 bg-rose-50 hover:bg-rose-100 text-rose-700 border border-rose-200 rounded-lg text-xs font-semibold transition-colors"
                                    >
                                        <FiTrash2 className="w-3.5 h-3.5" />
                                        <span>Clear All (Use Branch / Global Default)</span>
                                    </button>
                                )
                            )}
                        </div>

                        {/* Inherited Default Preview Banner */}
                        <div className="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-slate-200 bg-slate-50/80 px-4 py-3 text-xs">
                            <div className="flex items-center gap-2 text-slate-700">
                                <FiInfo className="w-4 h-4 text-primary shrink-0" />
                                <span>
                                    <strong className="font-semibold">Inherited Default:</strong>{' '}
                                    {inheritedDefault.days.length > 0 ? (
                            <span className="text-primary font-semibold">{inheritedDefault.days.join(', ')}</span>
                                    ) : (
                                        <span className="text-slate-500 italic">None configured</span>
                                    )}
                                </span>
                            </div>
                            <span className="text-[11px] font-medium px-2.5 py-0.5 rounded-full bg-white border border-slate-200 text-slate-600">
                                Source: {SOURCE_LABELS[inheritedDefault.source] || 'None'}
                                {selectedCompany?.name && inheritedDefault.source === 'branch' ? ` (${selectedCompany.name})` : ''}
                            </span>
                        </div>

                        {weeklyOffErrorMessages.length > 0 && (
                            <div className="p-3 rounded-lg bg-rose-50 border border-rose-200 text-xs text-rose-700 space-y-1">
                                {weeklyOffErrorMessages.map((msg, i) => (
                                    <div key={i}>{msg}</div>
                                ))}
                            </div>
                        )}

                        {/* Instant Live-Sync Day Selector & Effective Date */}
                        <div className="p-4 rounded-xl bg-slate-50 border border-slate-200/80 space-y-4">
                                        <div className="flex flex-wrap items-end justify-between gap-3">
                                            <div className="flex-1 min-w-[200px] max-w-xs">
                                                <label className="block text-[11px] font-semibold text-slate-600 uppercase tracking-wide mb-1">
                                                    Effective From Date *
                                                </label>
                                                    <div className="flex items-center gap-2">
                                                        <input
                                                            type="date"
                                                            className="w-full px-3 py-2 rounded-lg border border-slate-200 bg-white text-xs font-medium"
                                                            value={effectiveDate}
                                                            onChange={(e) => setEffectiveDate(e.target.value)}
                                                        />
                                                        {effectiveDate !== todayStr && (
                                                            <button
                                                                type="button"
                                                                onClick={() => setEffectiveDate(todayStr)}
                                                                className="px-2.5 py-2 rounded-lg bg-white border border-slate-200 hover:border-primary/40 text-[11px] font-semibold text-slate-700 hover:text-primary whitespace-nowrap transition-colors"
                                                                title="Switch editor to Today's date to schedule a new change"
                                                            >
                                                                Today
                                                            </button>
                                                        )}
                                                    </div>
                                                </div>

                                                <div className="flex flex-wrap items-center gap-1.5 text-[11px]">
                                                    <button
                                                        type="button"
                                                        onClick={() => applyPreset(['Friday', 'Saturday'])}
                                                        disabled={!effectiveDate}
                                                        className="px-2.5 py-1 rounded-md bg-white border border-slate-200 hover:border-primary/40 text-slate-600 hover:text-primary font-medium transition-colors"
                                                    >
                                                        Fri + Sat
                                                    </button>
                                                    <button
                                                        type="button"
                                                        onClick={() => applyPreset(['Saturday', 'Sunday'])}
                                                        disabled={!effectiveDate}
                                                        className="px-2.5 py-1 rounded-md bg-white border border-slate-200 hover:border-primary/40 text-slate-600 hover:text-primary font-medium transition-colors"
                                                    >
                                                        Sat + Sun
                                                    </button>
                                                    <button
                                                        type="button"
                                                        onClick={() => applyPreset(['Friday'])}
                                                        disabled={!effectiveDate}
                                                        className="px-2.5 py-1 rounded-md bg-white border border-slate-200 hover:border-primary/40 text-slate-600 hover:text-primary font-medium transition-colors"
                                                    >
                                                        Friday
                                                    </button>
                                                    <button
                                                        type="button"
                                                        onClick={() => applyPreset(['Sunday'])}
                                                        disabled={!effectiveDate}
                                                        className="px-2.5 py-1 rounded-md bg-white border border-slate-200 hover:border-primary/40 text-slate-600 hover:text-primary font-medium transition-colors"
                                                    >
                                                        Sunday
                                                    </button>
                                                    {selectedDaysForDate.length > 0 && (
                            <button
                                type="button"
                                onClick={() => applyPreset([])}
                                className="px-2.5 py-1 rounded-md bg-rose-50 hover:bg-rose-100 border border-rose-200 text-rose-700 font-medium transition-colors"
                            >
                                Clear Date
                            </button>
                        )}
                                            </div>
                                        </div>

                                        <div>
                                            <div className="flex flex-wrap items-center justify-between gap-2 mb-2">
                                                <label className="text-[11px] font-semibold text-slate-600 uppercase tracking-wide">
                                                    Click Day(s) to Add / Remove for{' '}
                                                    <span className="text-primary font-bold">{effectiveDate || 'Selected Date'}</span>{' '}
                                                    <span className="text-slate-500 normal-case font-medium">
                                                        ({selectedDaysForDate.length} selected)
                                                    </span>
                                                </label>
                                                <span className="text-[11px] text-slate-500">
                                                    Changes update the schedule below immediately
                                                </span>
                                            </div>

                                            <div className="grid grid-cols-4 sm:grid-cols-7 gap-2">
                                                {WEEK_DAYS.map((day) => {
                                                    const active = selectedDaysForDate.includes(day);
                                                    return (
                                                        <button
                                                            key={day}
                                                            type="button"
                                                            aria-pressed={active}
                                                            disabled={!effectiveDate}
                                                            onClick={() => toggleDay(day)}
                                                            className={`py-2 px-2 rounded-lg text-xs font-semibold border flex items-center justify-center gap-1 transition-all ${active
                                                                        ? 'bg-primary text-white border-primary shadow-sm'
                                                                        : 'bg-white text-slate-700 border-slate-200 hover:border-primary/40 hover:text-primary'
                                                                }`}
                                                        >
                                                            {active && <FiCheck className="w-3 h-3 shrink-0" />}
                                                            <span>{day.slice(0, 3)}</span>
                                                        </button>
                                                    );
                                                })}
                                            </div>
                                        </div>

                                            { hasNewerThanChosen && (
                                                <div className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-[11px] text-amber-900 flex items-start gap-2">
                                                    <FiAlertTriangle className="w-3.5 h-3.5 text-amber-600 shrink-0 mt-0.5" />
                                                    <p>
                                                        Note: Newer overrides after <strong>{effectiveDate}</strong> are also scheduled and take priority from their effective dates onward.
                                                    </p>
                                                </div>
                                            )}
                                </div>

                                {/* Grouped Table of Assigned Weekly Offs */}
                                {groupedEntries.length > 0 ? (
                                    <div className="overflow-hidden border border-slate-200 rounded-xl">
                                        <div className="overflow-x-auto">
                                            <table className="min-w-full divide-y divide-slate-200 text-left text-xs">
                                                <thead className="bg-slate-50 text-[11px] font-bold text-slate-500 uppercase tracking-wider">
                                                    <tr>
                                                        <th className="px-4 py-3">Effective Date</th>
                                                        <th className="px-4 py-3">Assigned Off Day(s)</th>
                                                        <th className="px-4 py-3 text-right">Status</th>
                                                    </tr>
                                                </thead>
                                                <tbody className="divide-y divide-slate-100 bg-white text-slate-700">
                                                    {groupedEntries.map((group) => {
                                                        const isActive = group.effectiveDate === activeDate;
                                                        const isUpcoming = group.effectiveDate !== 'Unscheduled' && group.effectiveDate > todayStr;
                                                        const isSelectedForEdit = group.effectiveDate === effectiveDate;
                                                        return (
                                                                <tr
                                                                    key={group.effectiveDate}
                                                                    className={`transition-colors ${isSelectedForEdit ? 'bg-primary-light/40' : 'hover:bg-slate-50/50'}`}
                                                                >
                                                                    <td className="px-4 py-3 font-medium text-slate-700 whitespace-nowrap">
                                                                        <button
                                                                            type="button"
                                                                            onClick={() => group.effectiveDate !== 'Unscheduled' && setEffectiveDate(group.effectiveDate)}
                                                                            className="inline-flex items-center gap-2 hover:text-primary transition-colors text-left"
                                                                            title="Click to edit days for this effective date"
                                                                        >
                                                                            <span>{group.effectiveDate}</span>
                                                                            {isSelectedForEdit && (
                                                                                <span className="text-[10px] font-semibold px-1.5 py-0.5 rounded bg-primary-light text-primary">
                                                                                    Editing
                                                                                </span>
                                                                            )}
                                                                        </button>
                                                                    </td>
                                                                    <td className="px-4 py-3">
                                                                        <div className="flex flex-wrap gap-1.5">
                                                                            {group.rows.map((row) => (
                                                                                <span
                                                                                    key={`${row._index}-${row.weekly_off_day}`}
                                                                                    className="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-md bg-primary-light text-primary border border-primary/20 font-semibold"
                                                                                >
                                                                                    <span>{row.weekly_off_day}</span>
                                                                                    <button
                                                                                        type="button"
                                                                                        onClick={() => handleRemoveIndex(row._index)}
                                                                                        className="text-primary/60 hover:text-rose-600 transition-colors"
                                                                                        title={`Remove ${row.weekly_off_day} on ${group.effectiveDate}`}
                                                                                    >
                                                                                        <FiTrash2 className="w-3.5 h-3.5" />
                                                                                    </button>
                                                                                </span>
                                                                            ))}
                                                                        </div>
                                                                    </td>
                                                                    <td className="px-4 py-3 text-right whitespace-nowrap">
                                                                        {isActive ? (
                                                                            <span className="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-semibold bg-emerald-50 text-emerald-700 border border-emerald-200">
                                                                                Active Now
                                                                            </span>
                                                                        ) : isUpcoming ? (
                                                                            <span className="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-semibold bg-amber-50 text-amber-700 border border-amber-200">
                                                                                Upcoming
                                                                            </span>
                                                                        ) : (
                                                                            <span className="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-semibold bg-slate-100 text-slate-500">
                                                                                Historical
                                                                            </span>
                                                                        )}
                                                                    </td>
                                                                </tr>
                                                                );
                                })}
                                                            </tbody>
                        </table>
                                        </div>
                                    </div>
                                ) : (
                                    <div className="text-center py-6 border-2 border-dashed border-slate-200 rounded-xl">
                                        <p className="text-xs text-slate-500">
                                                No staff-specific weekly offs configured. Click any day pill above to override, or leave empty to inherit{' '}
                                                <span className="font-semibold text-primary">
                                                    {inheritedDefault.days.length > 0 ? inheritedDefault.days.join(', ') : 'no weekly off days'}
                                                </span>{' '}
                                                ({SOURCE_LABELS[inheritedDefault.source] || 'Default'}).
                                        </p>
                                    </div>
                                )}
                            </div>
                            );
}
