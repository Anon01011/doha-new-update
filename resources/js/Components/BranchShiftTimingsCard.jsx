import React from 'react';
import { ClockIcon } from '@heroicons/react/24/outline';

const SHIFT_META = [
    { key: 'morning', label: 'Morning Shift', badge: 'bg-amber-50 text-amber-700 border-amber-200' },
    { key: 'evening', label: 'Evening Shift', badge: 'bg-blue-50 text-blue-700 border-blue-200' },
    { key: 'night', label: 'Night Shift', badge: 'bg-purple-50 text-purple-700 border-purple-200' },
    { key: 'full_day', label: 'Full Day Shift', badge: 'bg-emerald-50 text-emerald-700 border-emerald-200' },
    { key: 'half_day', label: 'Half Day Shift', badge: 'bg-sky-50 text-sky-700 border-sky-200' },
];

export default function BranchShiftTimingsCard({
    data,
    setData,
    errors = {},
    globalTimings = {},
}) {
    const useCustom = Boolean(data.use_custom_shifts);

    const handleToggleCustom = (enableCustom) => {
        if (enableCustom) {
            setData((prev) => {
                const updated = { ...prev, use_custom_shifts: true };
                SHIFT_META.forEach(({ key }) => {
                    const startKey = `shift_${key}_start`;
                    const endKey = `shift_${key}_end`;
                    if (!updated[startKey]) updated[startKey] = globalTimings[startKey] || '';
                    if (!updated[endKey]) updated[endKey] = globalTimings[endKey] || '';
                });
                return updated;
            });
        } else {
            setData((prev) => ({
                ...prev,
                use_custom_shifts: false,
                ...globalTimings,
            }));
        }
    };

    return (
        <div className="bg-white rounded-2xl border border-slate-200 shadow-sm overflow-hidden">
            <div className="px-5 py-3.5 border-b border-slate-100 flex flex-wrap items-center justify-between gap-3 bg-indigo-50/40">
                <div className="flex items-center gap-3">
                    <div className="w-7 h-7 rounded-lg bg-indigo-600 flex items-center justify-center shrink-0">
                        <ClockIcon className="w-3.5 h-3.5 text-white" />
                    </div>
                    <div>
                        <p className="text-[11px] font-semibold text-slate-800 uppercase tracking-wider">
                            Branch Shift Timings
                        </p>
                        <p className="text-[10px] text-slate-400 font-normal">
                            {useCustom
                                ? 'Custom shift roster start & end times for this branch'
                                : 'Inheriting shift timings from Global Attendance Settings'}
                        </p>
                    </div>
                </div>

                <div className="inline-flex rounded-xl border border-slate-200 bg-white p-1 shadow-xs">
                    <button
                        type="button"
                        onClick={() => handleToggleCustom(false)}
                        className={`px-3 py-1 rounded-lg text-[10px] font-semibold transition-all ${
                            !useCustom
                                ? 'bg-slate-900 text-white shadow-sm'
                                : 'text-slate-500 hover:text-slate-800'
                        }`}
                    >
                        Use Global Settings
                    </button>
                    <button
                        type="button"
                        onClick={() => handleToggleCustom(true)}
                        className={`px-3 py-1 rounded-lg text-[10px] font-semibold transition-all ${
                            useCustom
                                ? 'bg-indigo-600 text-white shadow-sm'
                                : 'text-slate-500 hover:text-slate-800'
                        }`}
                    >
                        Custom Branch Shifts
                    </button>
                </div>
            </div>

            <div className="p-5 space-y-3">
                <div className={`grid grid-cols-1 md:grid-cols-2 gap-3.5 ${!useCustom ? 'opacity-70' : ''}`}>
                    {SHIFT_META.map(({ key, label, badge }) => {
                        const startKey = `shift_${key}_start`;
                        const endKey = `shift_${key}_end`;
                        const startVal = useCustom ? (data[startKey] || '') : (globalTimings[startKey] || '');
                        const endVal = useCustom ? (data[endKey] || '') : (globalTimings[endKey] || '');

                        return (
                            <div
                                key={key}
                                className="p-3.5 rounded-xl border border-slate-200/80 bg-slate-50/70 space-y-2.5"
                            >
                                <div className="flex items-center justify-between gap-2">
                                    <span className="text-xs font-semibold text-slate-800">{label}</span>
                                    <span className={`text-[10px] px-2 py-0.5 rounded border font-medium ${badge}`}>
                                        {useCustom ? 'Branch' : 'Global'}
                                    </span>
                                </div>

                                <div className="grid grid-cols-2 gap-2.5">
                                    <div className="space-y-1">
                                        <label className="block text-[9px] font-semibold text-slate-400 uppercase tracking-wider">
                                            Start Time
                                        </label>
                                        <input
                                            type="time"
                                            disabled={!useCustom}
                                            value={startVal}
                                            onChange={(e) => setData(startKey, e.target.value)}
                                            className="w-full rounded-lg border-slate-200 bg-white px-2.5 py-1.5 text-xs text-slate-700 focus:border-indigo-400 focus:ring-2 focus:ring-indigo-500/10 disabled:bg-slate-100 disabled:text-slate-500 disabled:cursor-not-allowed"
                                        />
                                        {errors[startKey] && (
                                            <p className="text-[10px] text-rose-500">{errors[startKey]}</p>
                                        )}
                                    </div>
                                    <div className="space-y-1">
                                        <label className="block text-[9px] font-semibold text-slate-400 uppercase tracking-wider">
                                            End Time
                                        </label>
                                        <input
                                            type="time"
                                            disabled={!useCustom}
                                            value={endVal}
                                            onChange={(e) => setData(endKey, e.target.value)}
                                            className="w-full rounded-lg border-slate-200 bg-white px-2.5 py-1.5 text-xs text-slate-700 focus:border-indigo-400 focus:ring-2 focus:ring-indigo-500/10 disabled:bg-slate-100 disabled:text-slate-500 disabled:cursor-not-allowed"
                                        />
                                        {errors[endKey] && (
                                            <p className="text-[10px] text-rose-500">{errors[endKey]}</p>
                                        )}
                                    </div>
                                </div>

                                {useCustom && globalTimings[startKey] && globalTimings[endKey] && (
                                    <p className="text-[10px] text-slate-400">
                                        Global default: {globalTimings[startKey]} – {globalTimings[endKey]}
                                    </p>
                                )}
                            </div>
                        );
                    })}
                </div>
            </div>
        </div>
    );
}
