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
    FiPlus,
    FiRefreshCw,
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
    const [selectedDays, setSelectedDays] = useState(['Friday']);
    const [effectiveDate, setEffectiveDate] = useState(() => new Date().toLocaleDateString('en-CA'));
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

    const todayStr = new Date().toLocaleDateString('en-CA');
    const activeDate = useMemo(() => {
        const eligible = groupedEntries
            .filter((g) => g.effectiveDate !== 'Unscheduled' && g.effectiveDate <= todayStr)
            .map((g) => g.effectiveDate);
        return eligible.length > 0 ? eligible[0] : null;
    }, [groupedEntries, todayStr]);

    const existingOnChosenDate = useMemo(
        () => (weeklyOffs || []).filter((w) => normalizeDateOnly(w.effective_date) === effectiveDate),
        [weeklyOffs, effectiveDate],
    );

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

    const toggleDay = (day) => {
        setSelectedDays((prev) =>
            prev.includes(day) ? prev.filter((d) => d !== day) : [...prev, day],
        );
    };

    const handleAddDays = (replaceSameDate = false) => {
        if (!effectiveDate || selectedDays.length === 0) return;

        const baseRows = replaceSameDate
            ? (weeklyOffs || []).filter((w) => normalizeDateOnly(w.effective_date) !== effectiveDate)
            : [...(weeklyOffs || [])];

        const orderedDays = WEEK_DAYS.filter((d) => selectedDays.includes(d));
        orderedDays.forEach((day) => {
            const alreadyExists = baseRows.some(
                (row) => row.weekly_off_day === day && normalizeDateOnly(row.effective_date) === effectiveDate,
            );
            if (!alreadyExists) {
                baseRows.push({
                    weekly_off_day: day,
                    effective_date: effectiveDate,
                });
            }
        });

        onChange(baseRows);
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
                    <div className="p-2.5 bg-indigo-50 text-indigo-600 rounded-xl">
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
                    <FiInfo className="w-4 h-4 text-indigo-500 shrink-0" />
                    <span>
                        <strong className="font-semibold">Inherited Default:</strong>{' '}
                        {inheritedDefault.days.length > 0 ? (
                            <span className="text-indigo-700 font-semibold">{inheritedDefault.days.join(', ')}</span>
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

            {/* Multi-Day Selector & Effective Date Builder */}
            <div className="p-4 rounded-xl bg-slate-50 border border-slate-200/80 space-y-4">
                <div>
                    <div className="flex flex-wrap items-center justify-between gap-2 mb-2">
                        <label className="text-[11px] font-semibold text-slate-600 uppercase tracking-wide">
                            Select Day(s) of Week * <span className="text-indigo-600 normal-case font-medium">({selectedDays.length} selected)</span>
                        </label>
                        <div className="flex flex-wrap items-center gap-1.5 text-[11px]">
                            <button
                                type="button"
                                onClick={() => setSelectedDays(['Friday', 'Saturday'])}
                                className="px-2 py-0.5 rounded bg-white border border-slate-200 hover:border-indigo-300 text-slate-600 hover:text-indigo-700 font-medium transition-colors"
                            >
                                Fri + Sat
                            </button>
                            <button
                                type="button"
                                onClick={() => setSelectedDays(['Saturday', 'Sunday'])}
                                className="px-2 py-0.5 rounded bg-white border border-slate-200 hover:border-indigo-300 text-slate-600 hover:text-indigo-700 font-medium transition-colors"
                            >
                                Sat + Sun
                            </button>
                            <button
                                type="button"
                                onClick={() => setSelectedDays(['Friday'])}
                                className="px-2 py-0.5 rounded bg-white border border-slate-200 hover:border-indigo-300 text-slate-600 hover:text-indigo-700 font-medium transition-colors"
                            >
                                Friday
                            </button>
                            <button
                                type="button"
                                onClick={() => setSelectedDays(['Sunday'])}
                                className="px-2 py-0.5 rounded bg-white border border-slate-200 hover:border-indigo-300 text-slate-600 hover:text-indigo-700 font-medium transition-colors"
                            >
                                Sunday
                            </button>
                        </div>
                    </div>

                    <div className="grid grid-cols-4 sm:grid-cols-7 gap-2">
                        {WEEK_DAYS.map((day) => {
                            const active = selectedDays.includes(day);
                            return (
                                <button
                                    key={day}
                                    type="button"
                                    aria-pressed={active}
                                    onClick={() => toggleDay(day)}
                                    className={`py-2 px-2 rounded-lg text-xs font-semibold border flex items-center justify-center gap-1 transition-all ${
                                        active
                                            ? 'bg-indigo-600 text-white border-indigo-600 shadow-sm'
                                            : 'bg-white text-slate-700 border-slate-200 hover:border-indigo-300 hover:text-indigo-700'
                                    }`}
                                >
                                    {active && <FiCheck className="w-3 h-3 shrink-0" />}
                                    <span>{day.slice(0, 3)}</span>
                                </button>
                            );
                        })}
                    </div>
                </div>

                <div className="flex flex-wrap items-end gap-3">
                    <div className="flex-1 min-w-[180px]">
                        <label className="block text-[11px] font-semibold text-slate-600 uppercase tracking-wide mb-1">
                            Effective From *
                        </label>
                        <input
                            type="date"
                            className="w-full px-3 py-2 rounded-lg border border-slate-200 bg-white text-xs font-medium"
                            value={effectiveDate}
                            onChange={(e) => setEffectiveDate(e.target.value)}
                        />
                    </div>

                    <div className="flex flex-wrap items-center gap-2">
                        <button
                            type="button"
                            onClick={() => handleAddDays(false)}
                            disabled={!effectiveDate || selectedDays.length === 0}
                            className="inline-flex items-center gap-1.5 px-4 py-2 bg-indigo-600 hover:bg-indigo-700 disabled:opacity-50 text-white rounded-lg text-xs font-semibold transition-all shadow-sm"
                        >
                            <FiPlus className="w-3.5 h-3.5" />
                            <span>Add / Append Days</span>
                        </button>

                        {existingOnChosenDate.length > 0 && (
                            <button
                                type="button"
                                onClick={() => handleAddDays(true)}
                                disabled={!effectiveDate || selectedDays.length === 0}
                                className="inline-flex items-center gap-1.5 px-4 py-2 bg-amber-600 hover:bg-amber-700 disabled:opacity-50 text-white rounded-lg text-xs font-semibold transition-all shadow-sm"
                            >
                                <FiRefreshCw className="w-3.5 h-3.5" />
                                <span>Replace Date&apos;s Days</span>
                            </button>
                        )}
                    </div>
                </div>

                {(existingOnChosenDate.length > 0 || hasNewerThanChosen) && (
                    <div className="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-[11px] text-amber-900 flex items-start gap-2">
                        <FiAlertTriangle className="w-3.5 h-3.5 text-amber-600 shrink-0 mt-0.5" />
                        <div className="space-y-0.5">
                            {existingOnChosenDate.length > 0 && (
                                <p>
                                    Existing entries on <strong>{effectiveDate}</strong>: {existingOnChosenDate.map((w) => w.weekly_off_day).join(', ')}. Use <strong>Replace Date&apos;s Days</strong> to overwrite that date.
                                </p>
                            )}
                            {hasNewerThanChosen && (
                                <p>
                                    Note: Newer overrides after <strong>{effectiveDate}</strong> are already scheduled and take priority from their effective dates onward.
                                </p>
                            )}
                        </div>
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
                                    return (
                                        <tr key={group.effectiveDate} className="hover:bg-slate-50/50">
                                            <td className="px-4 py-3 font-medium text-slate-700 whitespace-nowrap">
                                                {group.effectiveDate}
                                            </td>
                                            <td className="px-4 py-3">
                                                <div className="flex flex-wrap gap-1.5">
                                                    {group.rows.map((row) => (
                                                        <span
                                                            key={`${row._index}-${row.weekly_off_day}`}
                                                            className="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-md bg-indigo-50 text-indigo-700 border border-indigo-200/70 font-semibold"
                                                        >
                                                            <span>{row.weekly_off_day}</span>
                                                            <button
                                                                type="button"
                                                                onClick={() => handleRemoveIndex(row._index)}
                                                                className="text-indigo-400 hover:text-rose-600 transition-colors"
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
                        No staff-specific weekly offs configured. Employee currently inherits{' '}
                        <span className="font-semibold text-indigo-700">
                            {inheritedDefault.days.length > 0 ? inheritedDefault.days.join(', ') : 'no weekly off days'}
                        </span>{' '}
                        ({SOURCE_LABELS[inheritedDefault.source] || 'Default'}).
                    </p>
                </div>
            )}
        </div>
    );
}
