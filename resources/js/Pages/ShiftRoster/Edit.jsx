import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, router } from '@inertiajs/react';
import { useState, useMemo } from 'react';
import ShiftTimeClockPickerModal from '@/Components/ShiftTimeClockPickerModal';
import { FiClock } from 'react-icons/fi';

const formatDate = (date) => {
    const d = new Date(date);
    const year = d.getFullYear();
    const month = String(d.getMonth() + 1).padStart(2, '0');
    const day = String(d.getDate()).padStart(2, '0');
    return `${year}-${month}-${day}`;
};

function getWeekDays(startDate) {
    const days = [];
    const start = new Date(startDate + 'T00:00:00');
    for (let i = 0; i < 7; i++) {
        const d = new Date(start);
        d.setDate(start.getDate() + i);
        days.push({
            date: formatDate(d),
            label: d.toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric' }),
            day: d.toLocaleDateString('en-US', { weekday: 'long' })
        });
    }
    return days;
}

export default function Edit({
    roster,
    shiftTemplates = {},
    globalShiftTemplates = {},
    branchHasCustomShifts = false,
    shiftTypes = [],
}) {
    const [templateSource, setTemplateSource] = useState(branchHasCustomShifts ? 'branch' : 'global');
    const [showClockModal, setShowClockModal] = useState(false);

    const activeTemplates = useMemo(() => {
        if (templateSource === 'global' && Object.keys(globalShiftTemplates || {}).length > 0) {
            return globalShiftTemplates;
        }
        return shiftTemplates || {};
    }, [templateSource, globalShiftTemplates, shiftTemplates]);

    const [entry, setEntry] = useState({
        shift_time: roster.shift_time || '',
        shift_type: roster.shift_type || '',
        designation: roster.designation || '',
        notes: roster.notes || '',
    });

    const handleChange = (field, value) => {
        setEntry(prev => ({ ...prev, [field]: value }));
    };

    const handleSubmit = (e) => {
        e.preventDefault();
        router.put(route('shift-rosters.update', { shift_roster: roster.id }), entry);
    };

    return (
        <AuthenticatedLayout>
            <Head title="Edit Shift Roster" />
            <div className="max-w-3xl mx-auto p-6 sm:p-8">
                <form onSubmit={handleSubmit} className="space-y-4">
                    <div className="bg-white rounded-xl border border-slate-200 shadow-sm p-6 sm:p-8 space-y-5">
                        <div className="flex flex-wrap items-center justify-between gap-3 border-b border-slate-100 pb-4">
                            <h1 className="text-xl font-semibold text-slate-900">Edit Shift Roster</h1>
                            <div className="inline-flex rounded-lg border border-slate-200 bg-slate-50 p-0.5">
                                <button
                                    type="button"
                                    onClick={() => setTemplateSource('branch')}
                                    className={`px-2.5 py-1 text-[10px] font-semibold rounded transition-all ${
                                        templateSource === 'branch'
                                            ? 'bg-indigo-600 text-white shadow-xs'
                                            : 'text-slate-500 hover:text-slate-800'
                                    }`}
                                >
                                    Branch Timings{branchHasCustomShifts ? ' ★' : ''}
                                </button>
                                <button
                                    type="button"
                                    onClick={() => setTemplateSource('global')}
                                    className={`px-2.5 py-1 text-[10px] font-semibold rounded transition-all ${
                                        templateSource === 'global'
                                            ? 'bg-slate-800 text-white shadow-xs'
                                            : 'text-slate-500 hover:text-slate-800'
                                    }`}
                                >
                                    Global Timings
                                </button>
                            </div>
                        </div>

                        {Object.keys(activeTemplates).length > 0 && (
                            <div className="space-y-1.5">
                                <label className="block text-xs font-medium text-slate-500">Quick Templates</label>
                                <div className="flex flex-wrap gap-2">
                                    {Object.entries(activeTemplates)
                                        .filter(([key]) => key !== 'custom')
                                        .map(([key, tpl]) => (
                                            <button
                                                key={key}
                                                type="button"
                                                onClick={() => setEntry(prev => ({
                                                    ...prev,
                                                    shift_time: tpl.time,
                                                    shift_type: tpl.type || prev.shift_type,
                                                }))}
                                                className="px-3 py-1.5 rounded-lg border border-slate-200 bg-slate-50 hover:bg-indigo-50 hover:border-indigo-200 text-xs text-slate-700 transition-all"
                                            >
                                                <span className="font-medium">{tpl.name}</span>
                                                {tpl.time && <span className="text-[11px] text-slate-400 ml-1.5">({tpl.time})</span>}
                                            </button>
                                        ))}
                                </div>
                            </div>
                        )}

                        <div>
                            <label className="block text-sm font-normal text-slate-700 mb-1">Shift Time</label>
                            <div className="relative flex items-center">
                                <input
                                    type="text"
                                    className="border border-slate-200 rounded-lg px-3 py-2 pr-10 w-full text-sm"
                                    value={entry.shift_time}
                                    onChange={e => handleChange('shift_time', e.target.value)}
                                />
                                <button
                                    type="button"
                                    title="Select shift time with clock"
                                    onClick={() => setShowClockModal(true)}
                                    className="absolute right-2 p-1.5 rounded-md text-slate-400 hover:text-indigo-600 hover:bg-indigo-50 transition-colors"
                                >
                                    <FiClock className="w-4 h-4" />
                                </button>
                            </div>
                        </div>
                        <div>
                            <label className="block text-sm font-normal text-slate-700 mb-1">Type</label>
                            {shiftTypes && shiftTypes.length > 0 ? (
                                <select
                                    className="border border-slate-200 rounded-lg px-3 py-2 w-full text-sm"
                                    value={entry.shift_type}
                                    onChange={e => handleChange('shift_type', e.target.value)}
                                >
                                    <option value="">General</option>
                                    {shiftTypes.map(t => <option key={t} value={t}>{t}</option>)}
                                </select>
                            ) : (
                                <input type="text" className="border border-slate-200 rounded-lg px-3 py-2 w-full text-sm" value={entry.shift_type} onChange={e => handleChange('shift_type', e.target.value)} />
                            )}
                        </div>
                        <div>
                            <label className="block text-sm font-normal text-slate-700 mb-1">Designation</label>
                            <input type="text" className="border border-slate-200 rounded-lg px-3 py-2 w-full text-sm" value={entry.designation} onChange={e => handleChange('designation', e.target.value)} />
                        </div>
                        <div>
                            <label className="block text-sm font-normal text-slate-700 mb-1">Notes</label>
                            <input type="text" className="border border-slate-200 rounded-lg px-3 py-2 w-full text-sm" value={entry.notes} onChange={e => handleChange('notes', e.target.value)} />
                        </div>
                        <div className="flex justify-end pt-2">
                            <button type="submit" className="bg-primary text-white px-6 py-2 rounded-lg hover:brightness-110 shadow-lg shadow-primary/20 active:scale-95 text-sm font-medium">Update Roster</button>
                        </div>
                    </div>
                </form>
            </div>

            <ShiftTimeClockPickerModal
                show={showClockModal}
                onClose={() => setShowClockModal(false)}
                initialValue={entry.shift_time}
                initialType={entry.shift_type}
                title="Select Shift Time"
                templates={activeTemplates}
                templateSourceLabel={templateSource === 'global' ? 'Global Timings' : (branchHasCustomShifts ? 'Branch Custom Timings' : 'Global Timings')}
                onApply={({ shift_time, shift_type }) => {
                    setEntry(prev => ({
                        ...prev,
                        shift_time,
                        shift_type: shift_type || prev.shift_type,
                    }));
                }}
            />
        </AuthenticatedLayout>
    );
} 