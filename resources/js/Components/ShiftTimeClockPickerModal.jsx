import React, { useState, useEffect, useMemo } from 'react';
import Modal from '@/Components/Modal';
import { FiClock, FiCheck, FiX } from 'react-icons/fi';

/**
 * Convert 24-hour "HH:MM" to { hour12, minute, period }
 */
function parse24To12(time24) {
    const [hRaw, mRaw] = String(time24 || '09:00').split(':');
    let h = parseInt(hRaw, 10);
    let m = parseInt(mRaw, 10);
    if (Number.isNaN(h) || h < 0 || h > 23) h = 9;
    if (Number.isNaN(m) || m < 0 || m > 59) m = 0;

    const period = h >= 12 ? 'PM' : 'AM';
    let hour12 = h % 12;
    if (hour12 === 0) hour12 = 12;
    return { hour12, minute: m, period };
}

/**
 * Convert { hour12, minute, period } to 24-hour "HH:MM"
 */
function to24String({ hour12, minute, period }) {
    let h = hour12 % 12;
    if (period === 'PM') h += 12;
    return `${String(h).padStart(2, '0')}:${String(minute).padStart(2, '0')}`;
}

/**
 * Format 24-hour "HH:MM" to canonical "g:i A" (e.g. "9:00 AM")
 */
export function format24To12Label(time24) {
    if (!time24) return '';
    const { hour12, minute, period } = parse24To12(time24);
    return `${hour12}:${String(minute).padStart(2, '0')} ${period}`;
}

/**
 * Parse strings like "9:00 AM - 5:00 PM", "9AM - 5PM", or "09:00 - 17:00"
 */
export function parseShiftRangeTo24(value) {
    const fallback = { start24: '09:00', end24: '17:00' };
    if (!value || typeof value !== 'string') return fallback;

    const amPmMatch = value.match(
        /(\d{1,2})(?::?(\d{2}))?\s*(AM|PM)\s*[-–—]\s*(\d{1,2})(?::?(\d{2}))?\s*(AM|PM)/i
    );
    if (amPmMatch) {
        const sH = parseInt(amPmMatch[1], 10);
        const sM = parseInt(amPmMatch[2] || '0', 10);
        const sP = amPmMatch[3].toUpperCase();
        const eH = parseInt(amPmMatch[4], 10);
        const eM = parseInt(amPmMatch[5] || '0', 10);
        const eP = amPmMatch[6].toUpperCase();
        return {
            start24: to24String({ hour12: sH, minute: sM, period: sP }),
            end24: to24String({ hour12: eH, minute: eM, period: eP }),
        };
    }

    const h24Match = value.match(/(\d{1,2}):(\d{2})\s*[-–—]\s*(\d{1,2}):(\d{2})/);
    if (h24Match) {
        return {
            start24: `${String(parseInt(h24Match[1], 10)).padStart(2, '0')}:${h24Match[2]}`,
            end24: `${String(parseInt(h24Match[3], 10)).padStart(2, '0')}:${h24Match[4]}`,
        };
    }

    return fallback;
}

/**
 * Calculate human-readable shift duration from two "HH:MM" strings
 */
function calculateDuration(start24, end24) {
    const [sH, sM] = start24.split(':').map(Number);
    const [eH, eM] = end24.split(':').map(Number);
    if ([sH, sM, eH, eM].some(Number.isNaN)) return '';
    const startMins = sH * 60 + sM;
    let endMins = eH * 60 + eM;
    const isOvernight = endMins <= startMins;
    if (isOvernight) endMins += 1440;
    const diff = endMins - startMins;
    const h = Math.floor(diff / 60);
    const m = diff % 60;
    const dur = m > 0 ? `${h}h ${m}m` : `${h}h`;
    return isOvernight ? `${dur} (Overnight)` : dur;
}

const DIAL_HOURS = [12, 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11];
const DIAL_MINUTES = [0, 5, 10, 15, 20, 25, 30, 35, 40, 45, 50, 55];

function AnalogClockDial({ time24, onChange }) {
    const [dialMode, setDialMode] = useState('hour'); // 'hour' | 'minute'
    const parsed = useMemo(() => parse24To12(time24), [time24]);

    const handleHourSelect = (h) => {
        onChange(to24String({ ...parsed, hour12: h }));
        setDialMode('minute');
    };

    const handleMinuteSelect = (m) => {
        onChange(to24String({ ...parsed, minute: m }));
    };

    const handlePeriodToggle = (period) => {
        onChange(to24String({ ...parsed, period }));
    };

    const items = dialMode === 'hour' ? DIAL_HOURS : DIAL_MINUTES;
    const selectedAngle =
        dialMode === 'hour'
            ? ((parsed.hour12 % 12) * 30) - 90
            : ((parsed.minute / 5) * 30) - 90;

    return (
        <div className="flex flex-col items-center gap-3">
            {/* Digital header + AM/PM toggle */}
            <div className="flex items-center gap-2">
                <div className="flex items-center bg-slate-100 rounded-xl p-1 border border-slate-200">
                    <button
                        type="button"
                        onClick={() => setDialMode('hour')}
                        className={`px-2.5 py-1 rounded-lg text-base font-bold transition-all ${
                            dialMode === 'hour'
                                ? 'bg-indigo-600 text-white shadow-sm'
                                : 'text-slate-700 hover:bg-white'
                        }`}
                    >
                        {String(parsed.hour12).padStart(2, '0')}
                    </button>
                    <span className="px-1 text-base font-bold text-slate-400">:</span>
                    <button
                        type="button"
                        onClick={() => setDialMode('minute')}
                        className={`px-2.5 py-1 rounded-lg text-base font-bold transition-all ${
                            dialMode === 'minute'
                                ? 'bg-indigo-600 text-white shadow-sm'
                                : 'text-slate-700 hover:bg-white'
                        }`}
                    >
                        {String(parsed.minute).padStart(2, '0')}
                    </button>
                </div>

                <div className="flex flex-col rounded-xl overflow-hidden border border-slate-200 bg-slate-100 p-0.5">
                    {['AM', 'PM'].map((p) => (
                        <button
                            key={p}
                            type="button"
                            onClick={() => handlePeriodToggle(p)}
                            className={`px-2 py-0.5 text-[10px] font-bold rounded-lg transition-all ${
                                parsed.period === p
                                    ? 'bg-slate-900 text-white shadow-xs'
                                    : 'text-slate-500 hover:text-slate-800'
                            }`}
                        >
                            {p}
                        </button>
                    ))}
                </div>
            </div>

            {/* Circular 12-hour analog clock face */}
            <div className="relative w-44 h-44 rounded-full bg-slate-50 border-2 border-slate-200 shadow-inner flex items-center justify-center select-none">
                {/* Center dot */}
                <div className="w-2.5 h-2.5 rounded-full bg-indigo-600 z-20" />

                {/* Hand line pointing to selected hour/minute */}
                <div
                    className="absolute left-1/2 top-1/2 origin-left h-0.5 bg-indigo-500 z-10 transition-transform duration-150"
                    style={{
                        width: '56px',
                        transform: `translateY(-50%) rotate(${selectedAngle}deg)`,
                    }}
                />

                {items.map((val, idx) => {
                    const angleRad = ((idx * 30 - 90) * Math.PI) / 180;
                    const radius = 64;
                    const x = Math.cos(angleRad) * radius;
                    const y = Math.sin(angleRad) * radius;
                    const isActive =
                        dialMode === 'hour' ? parsed.hour12 === val : parsed.minute === val;

                    return (
                        <button
                            key={val}
                            type="button"
                            onClick={() =>
                                dialMode === 'hour' ? handleHourSelect(val) : handleMinuteSelect(val)
                            }
                            style={{
                                transform: `translate(${x}px, ${y}px)`,
                            }}
                            className={`absolute w-8 h-8 rounded-full text-xs font-semibold flex items-center justify-center transition-all z-20 ${
                                isActive
                                    ? 'bg-indigo-600 text-white shadow-md scale-110'
                                    : 'text-slate-700 hover:bg-indigo-100 hover:text-indigo-700'
                            }`}
                        >
                            {dialMode === 'minute' ? String(val).padStart(2, '0') : val}
                        </button>
                    );
                })}
            </div>

            <p className="text-[10px] text-slate-400">
                {dialMode === 'hour' ? 'Tap hour on clock dial' : 'Tap minute (or type exact time below)'}
            </p>
        </div>
    );
}

export default function ShiftTimeClockPickerModal({
    show = false,
    onClose,
    initialValue = '',
    initialType = '',
    title = 'Select Shift Time',
    templates = {},
    templateSourceLabel = '',
    onApply,
    onSetWeeklyOff = null,
}) {
    const [start24, setStart24] = useState('09:00');
    const [end24, setEnd24] = useState('17:00');
    const [selectedType, setSelectedType] = useState('');
    const [activeDial, setActiveDial] = useState('start'); // 'start' | 'end'

    useEffect(() => {
        if (show) {
            const parsed = parseShiftRangeTo24(initialValue);
            setStart24(parsed.start24);
            setEnd24(parsed.end24);
            setSelectedType(initialType || '');
            setActiveDial('start');
        }
    }, [show, initialValue, initialType]);

    const formattedPreview = `${format24To12Label(start24)} - ${format24To12Label(end24)}`;
    const duration = calculateDuration(start24, end24);

    const handlePresetClick = (tpl) => {
        if (!tpl) return;
        if (tpl.start_time && tpl.end_time) {
            setStart24(tpl.start_time.slice(0, 5));
            setEnd24(tpl.end_time.slice(0, 5));
        } else if (tpl.time) {
            const parsed = parseShiftRangeTo24(tpl.time);
            setStart24(parsed.start24);
            setEnd24(parsed.end24);
        }
        if (tpl.type) {
            setSelectedType(tpl.type);
        }
    };

    const handleConfirm = () => {
        if (onApply) {
            onApply({
                shift_time: formattedPreview,
                shift_type: selectedType,
                start_time: start24,
                end_time: end24,
            });
        }
        if (onClose) onClose();
    };

    const presetEntries = Object.entries(templates || {}).filter(
        ([key, tpl]) => key !== 'custom' && tpl?.time
    );

    return (
        <Modal show={show} onClose={onClose} maxWidth="lg" zIndexClass="z-[950]">
            <div className="p-5 sm:p-6 bg-white rounded-2xl shadow-xl space-y-5">
                {/* Header */}
                <div className="flex items-center justify-between border-b border-slate-100 pb-3">
                    <div className="flex items-center gap-2.5">
                        <div className="w-9 h-9 rounded-xl bg-indigo-50 text-indigo-600 border border-indigo-100 flex items-center justify-center">
                            <FiClock className="w-4 h-4" />
                        </div>
                        <div>
                            <h3 className="text-sm font-bold text-slate-900">{title}</h3>
                            <p className="text-[11px] text-slate-400">
                                Use the interactive clock or time inputs to set start &amp; end time
                            </p>
                        </div>
                    </div>
                    <button
                        type="button"
                        onClick={onClose}
                        className="p-1.5 rounded-lg text-slate-400 hover:text-slate-700 hover:bg-slate-100 transition-colors"
                    >
                        <FiX className="w-4 h-4" />
                    </button>
                </div>

                {/* Preset Quick Chips */}
                {presetEntries.length > 0 && (
                    <div className="space-y-1.5">
                        <div className="flex items-center justify-between">
                            <span className="text-[10px] font-semibold text-slate-500 uppercase tracking-wider">
                                Quick Shift Presets
                            </span>
                            {templateSourceLabel && (
                                <span className="text-[10px] font-medium px-2 py-0.5 rounded-full bg-indigo-50 text-indigo-700 border border-indigo-100">
                                    {templateSourceLabel}
                                </span>
                            )}
                        </div>
                        <div className="flex flex-wrap gap-1.5">
                            {presetEntries.map(([key, tpl]) => (
                                <button
                                    key={key}
                                    type="button"
                                    onClick={() => handlePresetClick(tpl)}
                                    className="px-2.5 py-1.5 rounded-lg border border-slate-200 bg-slate-50 hover:bg-indigo-50 hover:border-indigo-200 text-left transition-all"
                                >
                                    <span className="block text-[10px] font-semibold text-slate-800">
                                        {tpl.name}
                                    </span>
                                    <span className="block text-[9px] text-slate-500">{tpl.time}</span>
                                </button>
                            ))}
                        </div>
                    </div>
                )}

                {/* Start / End Time Tab Selector + Clock Dial */}
                <div className="grid grid-cols-1 sm:grid-cols-2 gap-4 items-center bg-slate-50/60 p-4 rounded-xl border border-slate-200/80">
                    {/* Clock Dial */}
                    <div className="flex flex-col items-center gap-3">
                        <div className="inline-flex rounded-xl bg-white border border-slate-200 p-1 shadow-xs">
                            <button
                                type="button"
                                onClick={() => setActiveDial('start')}
                                className={`px-3 py-1 rounded-lg text-[11px] font-semibold transition-all ${
                                    activeDial === 'start'
                                        ? 'bg-indigo-600 text-white shadow-sm'
                                        : 'text-slate-600 hover:text-slate-900'
                                }`}
                            >
                                Clock: Start
                            </button>
                            <button
                                type="button"
                                onClick={() => setActiveDial('end')}
                                className={`px-3 py-1 rounded-lg text-[11px] font-semibold transition-all ${
                                    activeDial === 'end'
                                        ? 'bg-indigo-600 text-white shadow-sm'
                                        : 'text-slate-600 hover:text-slate-900'
                                }`}
                            >
                                Clock: End
                            </button>
                        </div>

                        <AnalogClockDial
                            time24={activeDial === 'start' ? start24 : end24}
                            onChange={(val) =>
                                activeDial === 'start' ? setStart24(val) : setEnd24(val)
                            }
                        />
                    </div>

                    {/* Direct Time Inputs & Preview */}
                    <div className="space-y-4">
                        <div
                            onClick={() => setActiveDial('start')}
                            className={`p-3 rounded-xl border transition-all cursor-pointer ${
                                activeDial === 'start'
                                    ? 'bg-white border-indigo-300 ring-2 ring-indigo-500/10'
                                    : 'bg-white border-slate-200'
                            }`}
                        >
                            <label className="block text-[10px] font-semibold text-slate-500 uppercase tracking-wider mb-1">
                                Start Time ({format24To12Label(start24)})
                            </label>
                            <input
                                type="time"
                                value={start24}
                                onChange={(e) => setStart24(e.target.value)}
                                className="w-full rounded-lg border-slate-200 bg-slate-50 px-3 py-2 text-xs font-medium text-slate-800 focus:border-indigo-500 focus:ring-indigo-500"
                            />
                        </div>

                        <div
                            onClick={() => setActiveDial('end')}
                            className={`p-3 rounded-xl border transition-all cursor-pointer ${
                                activeDial === 'end'
                                    ? 'bg-white border-indigo-300 ring-2 ring-indigo-500/10'
                                    : 'bg-white border-slate-200'
                            }`}
                        >
                            <label className="block text-[10px] font-semibold text-slate-500 uppercase tracking-wider mb-1">
                                End Time ({format24To12Label(end24)})
                            </label>
                            <input
                                type="time"
                                value={end24}
                                onChange={(e) => setEnd24(e.target.value)}
                                className="w-full rounded-lg border-slate-200 bg-slate-50 px-3 py-2 text-xs font-medium text-slate-800 focus:border-indigo-500 focus:ring-indigo-500"
                            />
                        </div>

                        <div className="p-3 rounded-xl bg-indigo-50 border border-indigo-100">
                            <p className="text-[10px] font-semibold text-indigo-600 uppercase tracking-wider">
                                Selected Shift Preview
                            </p>
                            <p className="text-sm font-bold text-slate-900 mt-0.5">{formattedPreview}</p>
                            {duration && (
                                <p className="text-[11px] text-indigo-700 mt-0.5">Duration: {duration}</p>
                            )}
                        </div>
                    </div>
                </div>

                {/* Footer Actions */}
                <div className="flex flex-wrap items-center justify-between gap-2.5 pt-2 border-t border-slate-100">
                    <div>
                        {onSetWeeklyOff && (
                            <button
                                type="button"
                                onClick={() => {
                                    onSetWeeklyOff();
                                    if (onClose) onClose();
                                }}
                                className="px-3.5 py-2 rounded-xl border border-amber-200 bg-amber-50 hover:bg-amber-100 text-xs font-semibold text-amber-800 transition-all"
                            >
                                Set as Weekly Off
                            </button>
                        )}
                    </div>
                    <div className="flex items-center gap-2.5">
                        <button
                            type="button"
                            onClick={onClose}
                            className="px-4 py-2 rounded-xl border border-slate-200 bg-white text-xs font-semibold text-slate-600 hover:bg-slate-50 transition-all"
                        >
                            Cancel
                        </button>
                        <button
                            type="button"
                            onClick={handleConfirm}
                            className="inline-flex items-center gap-1.5 px-5 py-2 rounded-xl bg-indigo-600 hover:bg-indigo-700 text-xs font-semibold text-white shadow-md shadow-indigo-600/20 active:scale-95 transition-all"
                        >
                            <FiCheck className="w-3.5 h-3.5" />
                            Apply Shift Time
                        </button>
                    </div>
                </div>
            </div>
        </Modal>
    );
}
