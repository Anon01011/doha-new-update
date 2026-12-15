import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, useForm, usePage, router } from '@inertiajs/react';
import { useState, useEffect, useMemo, useCallback } from 'react';
import ConfirmationModal from '@/Components/ConfirmationModal';
import Modal from '@/Components/Modal';
import ShiftTimeClockPickerModal from '@/Components/ShiftTimeClockPickerModal';
import {
    WEEK_DAYS,
    applyStagedWeeklyOffToEmployee,
    getEmployeeWeeklyOffInfo,
    isEmployeeWeeklyOff,
} from '@/helpers/weeklyOff';
import { FaExclamationTriangle } from 'react-icons/fa';
import { FiClock, FiCalendar, FiCheck, FiX } from 'react-icons/fi';

const formatDate = (date) => {
    const d = new Date(date);
    const year = d.getFullYear();
    const month = String(d.getMonth() + 1).padStart(2, '0');
    const day = String(d.getDate()).padStart(2, '0');
    return `${year}-${month}-${day}`;
};

// Utility functions
const getDaysInRange = (startDate, endDate) => {
    const days = [];
    const start = new Date(startDate + 'T00:00:00');
    const end = new Date(endDate + 'T00:00:00');
    for (let d = new Date(start); d <= end; d.setDate(d.getDate() + 1)) {
        days.push({
            date: formatDate(d),
            label: d.toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric' }),
            day: d.toLocaleDateString('en-US', { weekday: 'long' })
        });
    }
    return days;
};

const getWeekDays = (startDate) => {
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
};

const getMonthDays = (year, month) => {
    const days = [];
    const start = new Date(year, month, 1, 0, 0, 0);
    const end = new Date(year, month + 1, 0, 0, 0, 0);
    for (let d = new Date(start); d <= end; d.setDate(d.getDate() + 1)) {
        days.push({
            date: formatDate(d),
            label: d.toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric' }),
            day: d.toLocaleDateString('en-US', { weekday: 'long' })
        });
    }
    return days;
};

export default function Create({
    companies = [],
    departments: initialDepartments = [],
    employees: initialEmployees = [],
    shiftTemplates: initialShiftTemplates = {},
    globalShiftTemplates: initialGlobalShiftTemplates = {},
    branchHasCustomShifts: initialBranchHasCustomShifts = false,
    selectedCompany: initialSelectedCompany = '',
    selectedDepartment: initialSelectedDepartment = '',
    shiftTypes = [],
    approvedLeaves: initialApprovedLeaves = [],
    canManageWeeklyOffs: initialCanManageWeeklyOffs = false,
}) {
    // State management
    const { appSettings } = usePage().props;
    const [canManageWeeklyOffs, setCanManageWeeklyOffs] = useState(Boolean(initialCanManageWeeklyOffs));
    const [selectedCompany, setSelectedCompany] = useState(initialSelectedCompany || '');
    const [selectedDepartment, setSelectedDepartment] = useState(initialSelectedDepartment || '');
    const [departments, setDepartments] = useState(initialDepartments || []);
    const [employees, setEmployees] = useState(initialEmployees || []);
    const [shiftTemplates, setShiftTemplates] = useState(initialShiftTemplates || {});
    const [globalShiftTemplates, setGlobalShiftTemplates] = useState(initialGlobalShiftTemplates || {});
    const [branchHasCustomShifts, setBranchHasCustomShifts] = useState(Boolean(initialBranchHasCustomShifts));
    const [templateSource, setTemplateSource] = useState(initialBranchHasCustomShifts ? 'branch' : 'global');
    const [approvedLeaves, setApprovedLeaves] = useState(initialApprovedLeaves || []);
    const [isLoading, setIsLoading] = useState(false);
    const [selectedEmployees, setSelectedEmployees] = useState([]);
    const [viewMode, setViewMode] = useState('week');
    const [isSubmitting, setIsSubmitting] = useState(false);
    const [searchTerm, setSearchTerm] = useState('');
    const [clockPicker, setClockPicker] = useState({
        show: false,
        mode: 'cell', // 'cell' | 'bulk'
        empId: null,
        date: null,
        initialValue: '',
        initialType: '',
        title: 'Select Shift Time',
    });

    useEffect(() => { setDepartments(initialDepartments || []); }, [initialDepartments]);
    useEffect(() => { setEmployees(initialEmployees || []); }, [initialEmployees]);
    useEffect(() => { setShiftTemplates(initialShiftTemplates || {}); }, [initialShiftTemplates]);
    useEffect(() => { setGlobalShiftTemplates(initialGlobalShiftTemplates || {}); }, [initialGlobalShiftTemplates]);
    useEffect(() => {
        const hasCustom = Boolean(initialBranchHasCustomShifts);
        setBranchHasCustomShifts(hasCustom);
        setTemplateSource(hasCustom ? 'branch' : 'global');
    }, [initialBranchHasCustomShifts]);
    useEffect(() => { setApprovedLeaves(initialApprovedLeaves || []); }, [initialApprovedLeaves]);
    useEffect(() => { setCanManageWeeklyOffs(Boolean(initialCanManageWeeklyOffs)); }, [initialCanManageWeeklyOffs]);

    const activeShiftTemplates = useMemo(() => {
        if (templateSource === 'global' && Object.keys(globalShiftTemplates || {}).length > 0) {
            return globalShiftTemplates;
        }
        return shiftTemplates || {};
    }, [templateSource, globalShiftTemplates, shiftTemplates]);
    const [confirmingAction, setConfirmingAction] = useState({
        show: false,
        title: '',
        message: '',
        onConfirm: () => { },
        type: 'warning'
    });

    const [conflictModal, setConflictModal] = useState({
        show: false,
        total: 0,
        approved: 0,
        pending: 0,
        rejected: 0,
        conflicts: [],
        pendingEntries: []
    });

    // Date states
    const [weekStart, setWeekStart] = useState(() => {
        const today = new Date();
        today.setHours(0, 0, 0, 0);
        const day = today.getDay(), diff = today.getDate() - day + (day === 0 ? -6 : 1);
        return formatDate(new Date(today.setDate(diff)));
    });

    const [monthYear, setMonthYear] = useState(() => {
        const today = new Date();
        return { year: today.getFullYear(), month: today.getMonth() };
    });

    const [customStart, setCustomStart] = useState(() => {
        return formatDate(new Date());
    });

    const [customEnd, setCustomEnd] = useState(() => {
        const today = new Date();
        today.setDate(today.getDate() + 6);
        return formatDate(today);
    });

    const [rosterEntries, setRosterEntries] = useState({});
    const [stagedWeeklyOffs, setStagedWeeklyOffs] = useState({});
    const [weeklyOffModal, setWeeklyOffModal] = useState({
        show: false,
        targetEmpIds: [],
        selectedDays: ['Friday'],
        scope: 'roster_only', // 'roster_only' | 'schedule'
        mode: 'upsert_date',  // 'upsert_date' | 'replace_all' | 'clear_to_default'
        effectiveDate: '',
        title: 'Assign Weekly Off',
    });

    // Computed values
    const days = useMemo(() => {
        if (viewMode === 'week') return getWeekDays(weekStart);
        if (viewMode === 'month') return getMonthDays(monthYear.year, monthYear.month);
        if (viewMode === 'custom') return getDaysInRange(customStart, customEnd);
        return [];
    }, [viewMode, weekStart, monthYear, customStart, customEnd]);

    const filteredEmployees = useMemo(() => {
        return employees.filter(emp =>
            (!selectedDepartment || emp.department_id == selectedDepartment) &&
            (emp.name.toLowerCase().includes(searchTerm.toLowerCase()) ||
            (emp.designation && emp.designation.toLowerCase().includes(searchTerm.toLowerCase())))
        );
    }, [employees, selectedDepartment, searchTerm]);

    const isAllSelected = filteredEmployees.length > 0 && filteredEmployees.every(emp => selectedEmployees.includes(emp.id));

    // Pre-calculate weekly off map for all employees across all days in the current view (O(1) lookup, roster override + staged + 4-tier aware)
    const weeklyOffLookup = useMemo(() => {
        const lookup = {};
        employees.forEach(emp => {
            const effectiveEmp = applyStagedWeeklyOffToEmployee(emp, stagedWeeklyOffs[emp.id]);
            lookup[emp.id] = {};
            days.forEach(day => {
                const entry = rosterEntries[emp.id]?.[day.date];
                if (entry?.is_weekly_off_override) {
                    lookup[emp.id][day.date] = true;
                } else if (entry?.is_working_override) {
                    lookup[emp.id][day.date] = false;
                } else {
                    lookup[emp.id][day.date] = isEmployeeWeeklyOff(effectiveEmp, day.date, day.day, appSettings);
                }
            });
        });
        return lookup;
    }, [employees, days, appSettings, stagedWeeklyOffs, rosterEntries]);

    const employeeOffSummaryMap = useMemo(() => {
        const refDate = days[0]?.date || weekStart;
        const map = {};
        employees.forEach(emp => {
            const staged = stagedWeeklyOffs[emp.id];
            const effectiveEmp = applyStagedWeeklyOffToEmployee(emp, staged);
            const info = getEmployeeWeeklyOffInfo(effectiveEmp, refDate, appSettings);
            const rosterOnlyOffDays = days
                .filter(d => weeklyOffLookup[emp.id]?.[d.date])
                .map(d => d.day);
            const hasRosterCellOverride = days.some(d => {
                const entry = rosterEntries[emp.id]?.[d.date];
                return Boolean(entry?.is_weekly_off_override || entry?.is_working_override);
            });
            map[emp.id] = {
                days: hasRosterCellOverride ? Array.from(new Set(rosterOnlyOffDays)) : (info.days || []),
                source: staged ? 'staged' : (hasRosterCellOverride ? 'roster' : info.source),
            };
        });
        return map;
    }, [employees, days, weekStart, stagedWeeklyOffs, appSettings, weeklyOffLookup, rosterEntries]);

    // Pre-calculate approved leaves lookup: lookup[emp.id][day.date] = leave object | null
    const approvedLeavesLookup = useMemo(() => {
        const lookup = {};
        employees.forEach(emp => {
            lookup[emp.id] = {};
        });
        (approvedLeaves || []).forEach(leave => {
            if (!lookup[leave.employee_id]) {
                lookup[leave.employee_id] = {};
            }
            days.forEach(day => {
                const s = typeof leave.start_date === 'string' ? leave.start_date.slice(0, 10) : '';
                const e = typeof leave.end_date === 'string' ? leave.end_date.slice(0, 10) : '';
                if (day.date >= s && day.date <= e) {
                    lookup[leave.employee_id][day.date] = leave;
                }
            });
        });
        return lookup;
    }, [employees, approvedLeaves, days]);

    // Handlers
    const toggleSelectAll = () => {
        if (isAllSelected) {
            setSelectedEmployees(prev => prev.filter(id => !filteredEmployees.some(fe => fe.id === id)));
        } else {
            const newSelections = [...new Set([...selectedEmployees, ...filteredEmployees.map(emp => emp.id)])];
            setSelectedEmployees(newSelections);
        }
    };

    // Fetch employees
    // Employees are loaded via page reload when company/department changes

    const handleEntryChange = useCallback((empId, date, field, value) => {
        setRosterEntries(prev => ({
            ...prev,
            [empId]: {
                ...prev[empId],
                [date]: {
                    ...prev[empId]?.[date],
                    [field]: value,
                    date: date,
                    employee_id: empId
                }
            }
        }));
    }, []);

    const applyTemplateToAll = (templateName) => {
        if (templateName === 'custom') {
            setClockPicker({
                show: true,
                mode: 'bulk',
                empId: null,
                date: null,
                initialValue: '',
                initialType: '',
                title: `Custom Bulk Shift Time (${selectedEmployees.length} staff)`,
            });
            return;
        }

        const template = activeShiftTemplates[templateName];
        if (!template) return;

        setRosterEntries(prev => {
            const next = { ...prev };
            selectedEmployees.forEach(empId => {
                const newEmpEntries = { ...next[empId] };
                days.forEach(day => {
                    const activeLeave = approvedLeavesLookup[empId]?.[day.date];
                    const isWeeklyOff = weeklyOffLookup[empId]?.[day.date];
                    if (activeLeave || isWeeklyOff) return;
                    newEmpEntries[day.date] = {
                        ...newEmpEntries[day.date],
                        shift_time: template.time,
                        shift_type: template.type,
                        designation: template.designation,
                        date: day.date,
                        employee_id: empId
                    };
                });
                next[empId] = newEmpEntries;
            });
            return next;
        });
    };

    const applyClockPickerResult = ({ shift_time, shift_type }) => {
        if (clockPicker.mode === 'bulk') {
            setRosterEntries(prev => {
                const next = { ...prev };
                selectedEmployees.forEach(empId => {
                    const newEmpEntries = { ...next[empId] };
                    days.forEach(day => {
                        const activeLeave = approvedLeavesLookup[empId]?.[day.date];
                        const isWeeklyOff = weeklyOffLookup[empId]?.[day.date];
                        if (activeLeave || isWeeklyOff) return;
                        newEmpEntries[day.date] = {
                            ...newEmpEntries[day.date],
                            shift_time,
                            shift_type: shift_type || newEmpEntries[day.date]?.shift_type || '',
                            date: day.date,
                            employee_id: empId
                        };
                    });
                    next[empId] = newEmpEntries;
                });
                return next;
            });
            return;
        }

        if (clockPicker.empId && clockPicker.date) {
            setRosterEntries(prev => ({
                ...prev,
                [clockPicker.empId]: {
                    ...prev[clockPicker.empId],
                    [clockPicker.date]: {
                        ...prev[clockPicker.empId]?.[clockPicker.date],
                        shift_time,
                        shift_type: shift_type || prev[clockPicker.empId]?.[clockPicker.date]?.shift_type || '',
                        is_working_override: true,
                        is_weekly_off_override: false,
                        date: clockPicker.date,
                        employee_id: clockPicker.empId,
                    }
                }
            }));
        }
    };

    const toggleCellWeeklyOff = (empId, day) => {
        if (approvedLeavesLookup[empId]?.[day.date]) return;
        const currentlyOff = Boolean(weeklyOffLookup[empId]?.[day.date]);
        const fallbackShift = Object.values(activeShiftTemplates).find(t => t && t.time);

        setRosterEntries(prev => {
            const currentEntry = prev[empId]?.[day.date] || {};
            if (currentlyOff) {
                const restoreTime = (currentEntry.shift_time && currentEntry.shift_time !== 'Weekly Off')
                    ? currentEntry.shift_time
                    : (fallbackShift?.time || '');
                const restoreType = (currentEntry.shift_type && currentEntry.shift_type !== 'Weekly Off')
                    ? currentEntry.shift_type
                    : (fallbackShift?.type || '');
                return {
                    ...prev,
                    [empId]: {
                        ...prev[empId],
                        [day.date]: {
                            ...currentEntry,
                            shift_time: restoreTime,
                            shift_type: restoreType,
                            is_working_override: true,
                            is_weekly_off_override: false,
                            date: day.date,
                            employee_id: empId,
                        }
                    }
                };
            }

            return {
                ...prev,
                [empId]: {
                    ...prev[empId],
                    [day.date]: {
                        ...currentEntry,
                        shift_time: 'Weekly Off',
                        shift_type: 'Weekly Off',
                        is_weekly_off_override: true,
                        is_working_override: false,
                        date: day.date,
                        employee_id: empId,
                    }
                }
            };
        });
    };

    const setClockTargetAsWeeklyOff = () => {
        if (clockPicker.mode === 'bulk') {
            openWeeklyOffModal(selectedEmployees, `Assign Weekly Off (${selectedEmployees.length} staff)`);
            return;
        }
        if (clockPicker.empId && clockPicker.date) {
            const targetDay = days.find(d => d.date === clockPicker.date);
            if (!targetDay) return;
            if (!weeklyOffLookup[clockPicker.empId]?.[clockPicker.date]) {
                toggleCellWeeklyOff(clockPicker.empId, targetDay);
            }
        }
    };

    const openWeeklyOffModal = (targetIds, title = 'Assign Weekly Off') => {
        const cleanIds = Array.from(new Set((targetIds || []).filter(Boolean)));
        if (cleanIds.length === 0) return;

        const firstEmpSummary = employeeOffSummaryMap[cleanIds[0]];
        const initialDays = firstEmpSummary?.days?.length > 0 ? [...firstEmpSummary.days] : ['Friday'];
        const defaultEffDate = days[0]?.date || weekStart;

        setWeeklyOffModal({
            show: true,
            targetEmpIds: cleanIds,
            selectedDays: initialDays,
            scope: 'roster_only',
            mode: 'upsert_date',
            effectiveDate: defaultEffDate,
            title,
        });
    };

    const toggleWeeklyOffModalDay = (dayName) => {
        setWeeklyOffModal(prev => {
            const exists = prev.selectedDays.includes(dayName);
            const nextDays = exists
                ? prev.selectedDays.filter(d => d !== dayName)
                : [...prev.selectedDays, dayName];
            return { ...prev, selectedDays: nextDays, mode: prev.mode === 'clear_to_default' ? 'upsert_date' : prev.mode };
        });
    };

    const applyWeeklyOffModal = () => {
        const { targetEmpIds, selectedDays, scope, mode, effectiveDate } = weeklyOffModal;
        if (!targetEmpIds.length) return;
        if (mode !== 'clear_to_default' && selectedDays.length === 0) return;

        if (scope === 'schedule' && canManageWeeklyOffs) {
            const nextStagedMap = { ...stagedWeeklyOffs };
            targetEmpIds.forEach(empId => {
                nextStagedMap[empId] = {
                    mode,
                    days: mode === 'clear_to_default' ? [] : [...selectedDays],
                    effectiveDate: effectiveDate || days[0]?.date || weekStart,
                };
            });
            setStagedWeeklyOffs(nextStagedMap);

            setRosterEntries(prev => {
                const next = { ...prev };
                targetEmpIds.forEach(empId => {
                    const empObj = employees.find(e => e.id == empId);
                    const updatedEmp = applyStagedWeeklyOffToEmployee(empObj, nextStagedMap[empId]);
                    const newEmpEntries = { ...next[empId] };
                    days.forEach(day => {
                        if (approvedLeavesLookup[empId]?.[day.date]) return;
                        const isNewOff = isEmployeeWeeklyOff(updatedEmp, day.date, day.day, appSettings);
                        const prevEntry = newEmpEntries[day.date] || {};
                        if (isNewOff) {
                            newEmpEntries[day.date] = {
                                ...prevEntry,
                                shift_time: 'Weekly Off',
                                shift_type: 'Weekly Off',
                                is_weekly_off_override: false,
                                is_working_override: false,
                                date: day.date,
                                employee_id: empId,
                            };
                        } else if (prevEntry.shift_time === 'Weekly Off' || prevEntry.shift_type === 'Weekly Off' || prevEntry.is_weekly_off_override) {
                            newEmpEntries[day.date] = {
                                ...prevEntry,
                                shift_time: '',
                                shift_type: '',
                                is_weekly_off_override: false,
                                is_working_override: false,
                                date: day.date,
                                employee_id: empId,
                            };
                        } else if (prevEntry.is_working_override) {
                            newEmpEntries[day.date] = {
                                ...prevEntry,
                                is_working_override: false,
                            };
                        }
                    });
                    next[empId] = newEmpEntries;
                });
                return next;
            });
        } else {
            // This Roster Only: mark selected days Weekly Off and mark previously-off unselected days as working overrides
            setRosterEntries(prev => {
                const next = { ...prev };
                targetEmpIds.forEach(empId => {
                    const empObj = employees.find(e => e.id == empId);
                    const effectiveEmp = applyStagedWeeklyOffToEmployee(empObj, stagedWeeklyOffs[empId]);
                    const newEmpEntries = { ...next[empId] };
                    days.forEach(day => {
                        if (approvedLeavesLookup[empId]?.[day.date]) return;
                        const prevEntry = newEmpEntries[day.date] || {};
                        const shouldBeOff = selectedDays.includes(day.day);
                        const wasMasterOff = isEmployeeWeeklyOff(effectiveEmp, day.date, day.day, appSettings);

                        if (shouldBeOff) {
                            newEmpEntries[day.date] = {
                                ...prevEntry,
                                shift_time: 'Weekly Off',
                                shift_type: 'Weekly Off',
                                is_weekly_off_override: true,
                                is_working_override: false,
                                date: day.date,
                                employee_id: empId,
                            };
                        } else if (wasMasterOff || prevEntry.shift_time === 'Weekly Off' || prevEntry.shift_type === 'Weekly Off' || prevEntry.is_weekly_off_override) {
                            const fallbackShift = Object.values(activeShiftTemplates).find(t => t && t.time);
                            const preservedTime = (prevEntry.shift_time && prevEntry.shift_time !== 'Weekly Off')
                                ? prevEntry.shift_time
                                : (fallbackShift?.time || '');
                            const preservedType = (prevEntry.shift_type && prevEntry.shift_type !== 'Weekly Off')
                                ? prevEntry.shift_type
                                : (fallbackShift?.type || '');
                            newEmpEntries[day.date] = {
                                ...prevEntry,
                                shift_time: preservedTime,
                                shift_type: preservedType,
                                is_weekly_off_override: false,
                                is_working_override: Boolean(wasMasterOff),
                                date: day.date,
                                employee_id: empId,
                            };
                        }
                    });
                    next[empId] = newEmpEntries;
                });
                return next;
            });
        }

        setWeeklyOffModal(prev => ({ ...prev, show: false }));
    };

    const applyTemplatePerEmployee = (empId, templateName) => {
        const template = activeShiftTemplates[templateName];
        if (!template) return;

        setRosterEntries(prev => {
            const newEmpEntries = { ...prev[empId] };
            days.forEach(day => {
                const activeLeave = approvedLeavesLookup[empId]?.[day.date];
                if (activeLeave) {
                    newEmpEntries[day.date] = {
                        ...newEmpEntries[day.date],
                        shift_time: 'On Leave',
                        shift_type: 'Leave',
                        notes: `Approved ${activeLeave.leave_type || 'Leave'}`,
                        date: day.date,
                        employee_id: empId
                    };
                } else if (weeklyOffLookup[empId]?.[day.date]) {
                    newEmpEntries[day.date] = {
                        ...newEmpEntries[day.date],
                        shift_time: 'Weekly Off',
                        shift_type: 'Weekly Off',
                        date: day.date,
                        employee_id: empId
                    };
                } else {
                    newEmpEntries[day.date] = {
                        ...newEmpEntries[day.date],
                        shift_time: template.time,
                        shift_type: template.type,
                        designation: template.designation,
                        date: day.date,
                        employee_id: empId
                    };
                }
            });
            return { ...prev, [empId]: newEmpEntries };
        });
    };

    const buildWeeklyOffUpdatesPayload = () => {
        if (!canManageWeeklyOffs) return [];
        const updates = [];
        selectedEmployees.forEach(empId => {
            const staged = stagedWeeklyOffs[empId];
            if (staged) {
                updates.push({
                    employee_ids: [empId],
                    weekly_off_days: staged.days || [],
                    effective_date: staged.effectiveDate || null,
                    mode: staged.mode || 'upsert_date',
                });
            }
        });
        return updates;
    };

    const submitRosterEntries = (entries, confirmOverride = false) => {
        setIsSubmitting(true);
        router.post(route('shift-rosters.store'), {
            company_id: selectedCompany,
            department_id: selectedDepartment || null,
            entries: entries,
            weekly_off_updates: buildWeeklyOffUpdatesPayload(),
            week_start: viewMode === 'week' ? weekStart : null,
            confirm_override: confirmOverride,
        }, {
            onFinish: () => {
                setIsSubmitting(false);
                setConflictModal(prev => ({ ...prev, show: false }));
            }
        });
    };

    const handleSubmit = async (e) => {
        e.preventDefault();
        if (isSubmitting || selectedEmployees.length === 0) return;

        setIsSubmitting(true);
        const entries = [];
        selectedEmployees.forEach(empId => {
            days.forEach(day => {
                const entry = rosterEntries[empId]?.[day.date];
                if (entry && entry.shift_time) {
                    const entryDate = new Date(day.date + 'T00:00:00');
                    const dayOfWeek = entryDate.getDay();
                    const diff = entryDate.getDate() - dayOfWeek + (dayOfWeek === 0 ? -6 : 1);
                    const monday = new Date(entryDate);
                    monday.setDate(diff);
                    const entryWeekStart = formatDate(monday);

                    entries.push({
                        ...entry,
                        day: day.day,
                        week_start: entryWeekStart
                    });
                }
            });
        });

        const weeklyOffUpdates = buildWeeklyOffUpdatesPayload();
        if (entries.length === 0 && weeklyOffUpdates.length === 0) {
            setConfirmingAction({
                show: true,
                title: 'Empty Roster',
                message: 'Please fill at least one shift time or assign weekly offs before publishing.',
                type: 'warning',
                onConfirm: () => setConfirmingAction(prev => ({ ...prev, show: false }))
            });
            setIsSubmitting(false);
            return;
        }

        if (entries.length === 0) {
            submitRosterEntries(entries, false);
            return;
        }

        // Check for conflicts with existing shifts (approved or pending)
        try {
            const response = await window.axios.post(route('shift-rosters.checkConflicts'), {
                company_id: selectedCompany,
                week_start: viewMode === 'week' ? weekStart : null,
                entries: entries
            });

            if (response?.data?.has_conflicts) {
                setIsSubmitting(false);
                // Flatten grouped conflicts (per-employee with shifts[]) into flat rows for display
                const flatConflicts = [];
                (response.data.conflicts || []).forEach(emp => {
                    (emp.shifts || []).forEach(shift => {
                        flatConflicts.push({
                            employee_name: emp.employee_name,
                            department: emp.designation || '',
                            day: shift.day,
                            week_start: shift.week_start,
                            current_shift_time: shift.shift_time,
                            status: shift.status,
                        });
                    });
                });
                setConflictModal({
                    show: true,
                    total: response.data.total_conflicts || 0,
                    approved: response.data.approved_count || 0,
                    pending: response.data.pending_count || 0,
                    rejected: response.data.rejected_count || 0,
                    conflicts: flatConflicts,
                    pendingEntries: entries
                });
                return;
            }
        } catch (err) {
            console.error('Shift conflict check error:', err);
        }

        submitRosterEntries(entries, false);
    };

    const handleCompanyChange = async (companyId) => {
        setSelectedCompany(companyId);
        setSelectedDepartment('');
        setSelectedEmployees([]);

        if (!companyId) {
            setEmployees([]);
            setDepartments([]);
            return;
        }

        setIsLoading(true);
        try {
            const res = await window.axios.get(route('shift-rosters.create'), {
                params: { company: companyId, week_start: weekStart },
                headers: { 'Accept': 'application/json' }
            });

            if (res.data) {
                if (res.data.employees) setEmployees(res.data.employees);
                if (res.data.departments) setDepartments(res.data.departments);
                if (res.data.approvedLeaves) setApprovedLeaves(res.data.approvedLeaves);
                if (res.data.shiftTemplates) setShiftTemplates(res.data.shiftTemplates);
                if (res.data.globalShiftTemplates) setGlobalShiftTemplates(res.data.globalShiftTemplates);
                if (res.data.branchHasCustomShifts !== undefined) {
                    const hasCustom = Boolean(res.data.branchHasCustomShifts);
                    setBranchHasCustomShifts(hasCustom);
                    setTemplateSource(hasCustom ? 'branch' : 'global');
                }
                if (res.data.canManageWeeklyOffs !== undefined) {
                    setCanManageWeeklyOffs(Boolean(res.data.canManageWeeklyOffs));
                }
                setStagedWeeklyOffs({});

                if (typeof window !== 'undefined' && window.history) {
                    const url = new URL(window.location.href);
                    url.searchParams.set('company', companyId);
                    url.searchParams.delete('department');
                    window.history.replaceState({}, '', url.toString());
                }
            }
        } catch (error) {
            console.error('Error fetching branch data in create:', error);
            router.get(route('shift-rosters.create', { company: companyId }), {}, {
                preserveState: true,
                replace: true
            });
        } finally {
            setIsLoading(false);
        }
    };

    const handleDepartmentChange = (deptId) => {
        setSelectedDepartment(deptId);
        setSelectedEmployees([]);
        if (typeof window !== 'undefined' && window.history) {
            const url = new URL(window.location.href);
            if (deptId) {
                url.searchParams.set('department', deptId);
            } else {
                url.searchParams.delete('department');
            }
            window.history.replaceState({}, '', url.toString());
        }
    };

    return (
        <AuthenticatedLayout>
            <Head title="Create Shift Roster" />

            <div className="max-w-full mx-auto px-2 py-3 md:px-6 md:py-4 flex flex-col gap-4 bg-gray-50/50 min-h-screen">

                {/* Compact Control Bar */}
                <div className="sticky top-[-1px] z-50 bg-white/95 backdrop-blur-xl p-3 rounded-lg shadow-lg border border-white/40 mb-2 flex flex-col gap-2.5">
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <div className="flex items-center gap-3">
                            <div className="h-9 w-1 bg-indigo-600 rounded-full hidden md:block"></div>
                            <div>
                                <h2 className="text-lg font-normal text-gray-900 leading-tight">Create Shifts</h2>
                                <p className="text-[10px] font-normal text-gray-400 uppercase tracking-normal">{viewMode} perspective • {selectedEmployees.length} staff selected</p>
                            </div>
                        </div>

                        <div className="flex items-center gap-2.5 ml-auto">
                            {selectedCompany && (
                                <div className="inline-flex items-center gap-1.5 bg-gray-50 border border-gray-200 rounded-lg px-2 py-1">
                                    <span className="text-[10px] font-medium text-gray-500 uppercase tracking-wide hidden sm:inline">
                                        Timings:
                                    </span>
                                    <div className="inline-flex items-center bg-white rounded-md border border-gray-200 p-0.5 shadow-2xs">
                                        <button
                                            type="button"
                                            onClick={() => setTemplateSource('branch')}
                                            className={`px-2.5 py-1 text-[10px] font-semibold rounded transition-all ${
                                                templateSource === 'branch'
                                                    ? 'bg-indigo-600 text-white shadow-xs'
                                                    : 'text-gray-500 hover:text-gray-800'
                                            }`}
                                            title={branchHasCustomShifts ? 'Use selected branch custom shift timings' : 'Branch uses global defaults'}
                                        >
                                            Branch{branchHasCustomShifts ? ' ★' : ''}
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() => setTemplateSource('global')}
                                            className={`px-2.5 py-1 text-[10px] font-semibold rounded transition-all ${
                                                templateSource === 'global'
                                                    ? 'bg-slate-800 text-white shadow-xs'
                                                    : 'text-gray-500 hover:text-gray-800'
                                            }`}
                                            title="Use Global Attendance Settings shift timings"
                                        >
                                            Global
                                        </button>
                                    </div>
                                </div>
                            )}

                            <button
                                onClick={handleSubmit}
                                disabled={isSubmitting || selectedEmployees.length === 0}
                                className={`px-5 py-2 rounded-lg font-medium text-xs uppercase tracking-wide transition-all shadow-md active:scale-95 whitespace-nowrap ${isSubmitting || selectedEmployees.length === 0
                                    ? 'bg-gray-200 text-gray-400 cursor-not-allowed'
                                    : 'bg-indigo-600 text-white hover:bg-indigo-700 hover:shadow-indigo-200'
                                    }`}
                            >
                                {isSubmitting ? 'Processing...' : 'Publish Roster'}
                            </button>
                        </div>
                    </div>

                    {selectedEmployees.length > 0 && (
                        <div className="flex flex-wrap items-center gap-2 pt-2.5 border-t border-gray-100">
                            <span className="text-[10px] font-semibold text-gray-400 uppercase tracking-wider mr-1">
                                Bulk Apply:
                            </span>
                            <div className="flex flex-wrap items-center gap-1.5 flex-1">
                                {Object.entries(activeShiftTemplates).map(([tName, tpl]) => {
                                    const isCustom = tName === 'custom';
                                    return (
                                        <button
                                            key={tName}
                                            type="button"
                                            title={tpl?.time || 'Pick custom start and end time'}
                                            onClick={() => applyTemplateToAll(tName)}
                                            className={`px-2.5 py-1.5 rounded-lg border transition-all shadow-2xs text-left group ${
                                                isCustom
                                                    ? 'bg-indigo-50/70 border-indigo-200 text-indigo-700 hover:bg-indigo-600 hover:text-white hover:border-indigo-600 flex items-center gap-1.5'
                                                    : 'bg-gray-50/80 border-gray-200 text-gray-700 hover:bg-primary hover:text-white hover:border-primary flex flex-col leading-tight'
                                            }`}
                                        >
                                            {isCustom ? (
                                                <>
                                                    <FiClock className="w-3.5 h-3.5 shrink-0" />
                                                    <span className="text-[11px] font-semibold">Custom Time</span>
                                                </>
                                            ) : (
                                                <>
                                                    <span className="text-[11px] font-semibold capitalize">
                                                        {tName.replace('_', ' ')}
                                                    </span>
                                                    {tpl?.time && (
                                                        <span className="text-[9px] text-gray-400 group-hover:text-white/85 whitespace-nowrap mt-0.5">
                                                            {tpl.time}
                                                        </span>
                                                    )}
                                                </>
                                            )}
                                        </button>
                                    );
                                })}
                                <button
                                    type="button"
                                    onClick={() => openWeeklyOffModal(selectedEmployees, `Assign Weekly Off (${selectedEmployees.length} staff)`)}
                                    className="px-2.5 py-1.5 rounded-lg border border-amber-200 bg-amber-50/80 text-amber-800 hover:bg-amber-600 hover:text-white hover:border-amber-600 transition-all shadow-2xs flex items-center gap-1.5"
                                    title="Assign weekly off days for selected employees (for this roster only or permanently)"
                                >
                                    <FiCalendar className="w-3.5 h-3.5 shrink-0" />
                                    <span className="text-[11px] font-semibold">Set Weekly Off</span>
                                </button>
                            </div>
                        </div>
                    )}
                </div>

                <div className="flex flex-col lg:flex-row gap-4 lg:h-[calc(100vh-190px)] min-h-[500px]">
                    {/* Left Panel: Compact Filters & Selection */}
                    <div className="lg:w-[320px] flex flex-col gap-3 h-full overflow-hidden">
                        <div className="bg-white p-4 rounded-lg shadow-sm border border-gray-200 flex flex-col gap-4">
                            <div className="space-y-1">
                                <label className="text-[10px] font-normal text-gray-400 uppercase">Branch</label>
                                <select
                                    value={selectedCompany}
                                    onChange={e => handleCompanyChange(e.target.value)}
                                    className="w-full text-xs font-normal rounded-lg border-gray-100 bg-gray-50 focus:ring-indigo-500 py-2"
                                >
                                    <option value="">Choose Branch</option>
                                    {companies.map(c => <option key={c.id} value={c.id}>{c.name}</option>)}
                                </select>
                            </div>

                            <div className="space-y-1">
                                <label className="text-[10px] font-normal text-gray-400 uppercase">Department</label>
                                <select
                                    value={selectedDepartment}
                                    onChange={e => handleDepartmentChange(e.target.value)}
                                    className="w-full text-xs font-normal rounded-lg border-gray-100 bg-gray-50 focus:ring-indigo-500 py-2"
                                    disabled={!selectedCompany}
                                >
                                    <option value="">All Departments</option>
                                    {departments
                                        .filter(d => !selectedCompany || !d.company_id || d.company_id == selectedCompany)
                                        .map(d => <option key={d.id} value={d.id}>{d.name}</option>)}
                                </select>
                            </div>

                            <div className="grid grid-cols-3 gap-1 bg-gray-50 p-1 rounded-lg">
                                {['week', 'month', 'custom'].map(mode => (
                                    <button
                                        key={mode}
                                        onClick={() => setViewMode(mode)}
                                        className={`py-1.5 text-[10px] font-normal rounded-lg transition-all capitalize border ${viewMode === mode ? 'bg-white text-indigo-600 border-gray-200 shadow-sm' : 'text-gray-400 border-transparent hover:text-gray-600'
                                            }`}
                                    >
                                        {mode}
                                    </button>
                                ))}
                            </div>

                            <div className="space-y-1">
                                {viewMode === 'week' && <input type="date" value={weekStart} onChange={e => setWeekStart(e.target.value)} className="w-full text-xs font-normal rounded-lg border-gray-100 bg-gray-50 py-2" />}
                                {viewMode === 'month' && (
                                    <div className="flex gap-1">
                                        <select value={monthYear.month} onChange={e => setMonthYear(p => ({ ...p, month: parseInt(e.target.value) }))} className="flex-1 text-[10px] font-normal rounded-lg border-gray-100 bg-gray-50 py-2">
                                            {Array.from({ length: 12 }, (_, i) => <option key={i} value={i}>{new Date(0, i).toLocaleString('en-US', { month: 'short' })}</option>)}
                                        </select>
                                        <input type="number" value={monthYear.year} onChange={e => setMonthYear(p => ({ ...p, year: parseInt(e.target.value) }))} className="w-20 text-[10px] font-normal rounded-lg border-gray-100 bg-gray-50 py-2" />
                                    </div>
                                )}
                                {viewMode === 'custom' && (
                                    <div className="flex flex-col gap-1">
                                        <input type="date" value={customStart} onChange={e => setCustomStart(e.target.value)} className="text-[10px] font-normal rounded-lg border-gray-100 bg-gray-50 py-1" />
                                        <input type="date" value={customEnd} onChange={e => setCustomEnd(e.target.value)} className="text-[10px] font-normal rounded-lg border-gray-100 bg-gray-50 py-1" />
                                    </div>
                                )}
                            </div>
                        </div>

                        <div className="bg-white rounded-lg shadow-sm border border-gray-200 flex flex-col flex-1 min-h-0 overflow-hidden relative">
                            {isLoading && (
                                <div className="absolute inset-0 bg-white/70 backdrop-blur-[1px] z-30 flex items-center justify-center rounded-lg">
                                    <div className="flex items-center gap-2 px-3 py-1.5 bg-white shadow-md rounded-full border border-indigo-100 text-indigo-600 text-xs font-normal">
                                        <svg className="animate-spin h-3.5 w-3.5 text-indigo-600" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                                            <circle className="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" strokeWidth="4"></circle>
                                            <path className="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                                        </svg>
                                        <span>Loading staff...</span>
                                    </div>
                                </div>
                            )}
                            <div className="p-4 border-b border-gray-50 space-y-3">
                                <div className="flex justify-between items-center">
                                    <h3 className="text-[10px] font-normal text-gray-400 uppercase tracking-normal">Employees ({employees.length})</h3>
                                    <button
                                        onClick={toggleSelectAll}
                                        className={`text-[9px] font-normal px-2 py-0.5 rounded border transition-all ${isAllSelected ? 'bg-indigo-600 text-white border-indigo-700' : 'bg-gray-50 text-gray-500 border-gray-200 hover:border-indigo-400'
                                            }`}
                                    >
                                        {isAllSelected ? 'DESELECT ALL' : 'SELECT ALL'}
                                    </button>
                                </div>
                                <div className="relative">
                                    <input
                                        type="text"
                                        placeholder="Search by name..."
                                        value={searchTerm}
                                        onChange={e => setSearchTerm(e.target.value)}
                                        className="w-full pl-9 pr-4 py-1.5 text-xs font-normal rounded-lg border-gray-100 bg-gray-50 focus:ring-indigo-500"
                                    />
                                    <svg className="absolute left-3 top-2 h-3.5 w-3.5 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="3" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" /></svg>
                                </div>
                            </div>

                            <div className="flex-1 overflow-y-auto p-2 scrollbar-hide">
                                <div className="space-y-0.5">
                                    {filteredEmployees.map(emp => (
                                        <label key={emp.id} className={`flex items-center gap-3 p-2 rounded-lg cursor-pointer transition-all border ${selectedEmployees.includes(emp.id) ? 'bg-indigo-50 border-indigo-100 shadow-sm' : 'border-transparent hover:bg-gray-50'}`}>
                                            <input
                                                type="checkbox"
                                                checked={selectedEmployees.includes(emp.id)}
                                                onChange={e => {
                                                    if (e.target.checked) setSelectedEmployees(p => [...p, emp.id]);
                                                    else setSelectedEmployees(p => p.filter(id => id !== emp.id));
                                                }}
                                                className="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500 h-3.5 w-3.5"
                                            />
                                            <div className="min-w-0 flex-1">
                                                <p className="text-xs font-normal text-gray-800 truncate leading-tight">{emp.name}</p>
                                                <p className="text-[9px] font-normal text-gray-400 truncate uppercase mt-0.5">{emp.designation || 'Staff'}</p>
                                            </div>
                                        </label>
                                    ))}
                                </div>
                            </div>
                        </div>
                    </div>

                    {/* Right Panel: High-Density Roster Grid */}
                    <div className="flex-1 min-w-0 bg-white shadow-sm border border-gray-200 rounded-lg overflow-hidden flex flex-col h-full">
                        {selectedEmployees.length > 0 ? (
                            <div className="flex flex-col h-full overflow-hidden">
                                <div className="p-3 bg-gray-50 border-b border-gray-100 flex justify-between items-center shrink-0">
                                    <span className="text-[10px] font-normal text-gray-500 uppercase">Roster Worksheet • {days.length} Days</span>
                                    <span className="text-[9px] font-normal text-indigo-500 bg-indigo-50 px-2 py-0.5 rounded-full border border-indigo-100">Live Editing Enabled</span>
                                </div>
                                <div className="flex-1 overflow-auto bg-white custom-scrollbar">
                                    <table className="min-w-full border-separate border-spacing-0">
                                        <thead className="sticky top-0 z-40 bg-white">
                                            <tr>
                                                <th className="p-0 sticky left-0 z-50 bg-white border-r border-b border-gray-200 min-w-[180px]">
                                                    <div className="px-4 py-3 text-left text-[9px] font-normal text-gray-400 uppercase tracking-normal bg-gray-50/80">Staff Member</div>
                                                </th>
                                                {days.map(day => (
                                                    <th key={day.date} className="p-0 border-r border-b border-gray-100 min-w-[220px] bg-gray-50/30">
                                                        <div className="px-3 py-2 flex flex-col items-center">
                                                            <span className="text-[8px] font-normal text-indigo-500 uppercase">{day.day.slice(0, 3)}</span>
                                                            <span className="text-[11px] font-normal text-gray-800">{day.label}</span>
                                                        </div>
                                                    </th>
                                                ))}
                                            </tr>
                                        </thead>
                                        <tbody className="divide-y divide-gray-50">
                                            {selectedEmployees.map(empId => {
                                                const employee = employees.find(e => e.id == empId);
                                                const offInfo = employeeOffSummaryMap[empId] || { days: [], source: 'none' };
                                                const offLabel = offInfo.days.length > 0
                                                    ? offInfo.days.map(d => d.slice(0, 3)).join(', ')
                                                    : 'None';
                                                return (
                                                    <tr key={empId} className="hover:bg-indigo-50/20 transition-colors group">
                                                        <td className="p-0 sticky left-0 z-30 bg-white group-hover:bg-indigo-50/10 border-r border-gray-100 transition-colors">
                                                            <div className="px-4 py-3">
                                                                <p className="text-xs font-normal text-gray-900 leading-tight">{employee?.name}</p>
                                                                <button
                                                                    type="button"
                                                                    onClick={() => openWeeklyOffModal([empId], `Weekly Off • ${employee?.name || 'Staff'}`)}
                                                                    className={`mt-1 inline-flex items-center gap-1 px-1.5 py-0.5 rounded text-[9px] font-medium border transition-colors ${
                                                                        offInfo.source === 'staged' || offInfo.source === 'roster'
                                                                            ? 'bg-amber-100 text-amber-800 border-amber-300'
                                                                            : 'bg-amber-50/70 text-amber-700 border-amber-200/70 hover:bg-amber-100'
                                                                    }`}
                                                                    title="Click to change weekly off days for this employee"
                                                                >
                                                                    <FiCalendar className="w-2.5 h-2.5" />
                                                                    Off: {offLabel}
                                                                    {offInfo.source === 'staged' && ' (Pending)'}
                                                                    {offInfo.source === 'roster' && ' (This Roster)'}
                                                                </button>
                                                                <div className="flex gap-1 mt-1.5 opacity-0 group-hover:opacity-100 transition-all">
                                                                    {Object.keys(activeShiftTemplates).filter(k => k !== 'custom').slice(0, 2).map(tName => (
                                                                        <button
                                                                            key={tName}
                                                                            type="button"
                                                                            title={activeShiftTemplates[tName]?.time}
                                                                            onClick={() => applyTemplatePerEmployee(empId, tName)}
                                                                            className="px-1.5 py-0.5 text-[7px] font-normal bg-white border border-gray-200 rounded text-gray-500 hover:bg-gray-900 hover:text-white hover:border-gray-900 transition-all uppercase"
                                                                        >
                                                                            {tName}
                                                                        </button>
                                                                    ))}
                                                                </div>
                                                            </div>
                                                        </td>
                                                        {days.map(day => {
                                                            const entry = rosterEntries[empId]?.[day.date] || {};
                                                            const isWeeklyOff = weeklyOffLookup[empId]?.[day.date] || false;
                                                            const activeLeave = approvedLeavesLookup[empId]?.[day.date] || null;
                                                            const isLeave = Boolean(activeLeave);

                                                            return (
                                                                <td key={day.date} className={`p-1.5 border-r border-gray-50 last:border-r-0 transition-colors ${isLeave ? 'bg-rose-50/60 border-rose-100' : isWeeklyOff ? 'bg-amber-50/20' : ''}`}>
                                                                    <div className="flex flex-col gap-1">
                                                                        <div className="flex items-center justify-between gap-1 min-h-[16px]">
                                                                            {isLeave ? (
                                                                                <span className="text-[8px] font-bold text-rose-700 bg-rose-100/90 border border-rose-200 px-1.5 py-0.5 rounded uppercase tracking-wider leading-none flex items-center gap-1 shadow-xs">
                                                                                    <span className="w-1.5 h-1.5 rounded-full bg-rose-500 inline-block animate-pulse"></span>
                                                                                    On Leave ({activeLeave.leave_type || 'Leave'})
                                                                                </span>
                                                                            ) : isWeeklyOff ? (
                                                                                <span className="text-[8px] font-bold text-amber-600 bg-amber-100/70 px-1.5 py-0.5 rounded uppercase tracking-wider leading-none">
                                                                                    {entry.is_weekly_off_override ? 'Roster Off' : 'Weekly Off'}
                                                                                </span>
                                                                            ) : entry.is_working_override ? (
                                                                                <span className="text-[8px] font-semibold text-indigo-600 bg-indigo-50 px-1.5 py-0.5 rounded uppercase tracking-wider leading-none">
                                                                                    Work Override
                                                                                </span>
                                                                            ) : (
                                                                                <span />
                                                                            )}
                                                                            {!isLeave && (
                                                                                <button
                                                                                    type="button"
                                                                                    onClick={() => toggleCellWeeklyOff(empId, day)}
                                                                                    className={`text-[8px] font-semibold px-1.5 py-0.5 rounded border transition-all ${
                                                                                        isWeeklyOff
                                                                                            ? 'opacity-80 group-hover:opacity-100 bg-white text-slate-600 border-slate-200 hover:border-indigo-300 hover:text-indigo-700'
                                                                                            : 'opacity-0 group-hover:opacity-100 bg-amber-50/90 text-amber-700 border-amber-200 hover:bg-amber-100'
                                                                                    }`}
                                                                                    title={isWeeklyOff ? 'Override to working day for this roster' : 'Mark this cell as Weekly Off for this roster'}
                                                                                >
                                                                                    {isWeeklyOff ? 'Work Day' : 'Set Off'}
                                                                                </button>
                                                                            )}
                                                                        </div>
                                                                        <div className="relative flex items-center">
                                                                            <input
                                                                                type="text"
                                                                                placeholder={isLeave ? `On Leave (${activeLeave.leave_type})` : isWeeklyOff ? "Weekly Off" : "HH:MM AM - HH:MM PM"}
                                                                                value={isLeave ? 'On Leave' : (isWeeklyOff ? 'Weekly Off' : (entry.shift_time || ''))}
                                                                                readOnly={isLeave || isWeeklyOff}
                                                                                onChange={e => handleEntryChange(empId, day.date, 'shift_time', e.target.value)}
                                                                                className={`w-full text-[10px] font-normal p-1.5 pr-7 border rounded-lg transition-all ${isLeave ? 'bg-rose-50/90 border-rose-200 placeholder-rose-500 text-rose-800 font-semibold focus:ring-rose-200 focus:border-rose-300' : isWeeklyOff ? 'bg-amber-50/70 border-amber-200/70 placeholder-amber-400 text-amber-800 font-medium' : 'bg-gray-50/80 border-transparent focus:bg-white focus:border-indigo-100 focus:ring-1 focus:ring-indigo-100'}`}
                                                                            />
                                                                            {!isLeave && (
                                                                                <button
                                                                                    type="button"
                                                                                    title="Pick shift time with clock"
                                                                                    onClick={() => setClockPicker({
                                                                                        show: true,
                                                                                        mode: 'cell',
                                                                                        empId,
                                                                                        date: day.date,
                                                                                        initialValue: entry.shift_time || '',
                                                                                        initialType: entry.shift_type || '',
                                                                                        title: `${employee?.name || 'Employee'} • ${day.label}`,
                                                                                    })}
                                                                                    className="absolute right-1.5 p-1 rounded text-gray-400 hover:text-indigo-600 hover:bg-indigo-50 transition-colors"
                                                                                >
                                                                                    <FiClock className="w-3 h-3" />
                                                                                </button>
                                                                            )}
                                                                        </div>
                                                                        <div className="flex gap-1">
                                                                            <select
                                                                                value={entry.shift_type || (isLeave ? 'Leave' : '')}
                                                                                onChange={e => handleEntryChange(empId, day.date, 'shift_type', e.target.value)}
                                                                                className={`flex-1 text-[9px] font-normal p-1 border rounded-lg focus:ring-0 focus:bg-white ${isLeave ? 'bg-rose-50 border-rose-200 text-rose-700 font-medium' : 'bg-gray-50/40 border-transparent'}`}
                                                                            >
                                                                                <option value="">Type</option>
                                                                                {isLeave && <option value="Leave">Leave</option>}
                                                                                {shiftTypes.map(t => <option key={t} value={t}>{t}</option>)}
                                                                            </select>
                                                                            <input
                                                                                type="text"
                                                                                placeholder="Note"
                                                                                value={entry.notes || (isLeave ? `Approved ${activeLeave.leave_type}` : '')}
                                                                                onChange={e => handleEntryChange(empId, day.date, 'notes', e.target.value)}
                                                                                className="w-16 text-[9px] font-normal p-1 bg-gray-50/40 border-transparent rounded-lg focus:ring-0 focus:bg-white"
                                                                            />
                                                                        </div>
                                                                    </div>
                                                                </td>
                                                            );
                                                        })}
                                                    </tr>
                                                );
                                            })}
                                        </tbody>
                                    </table>
                                </div>
                            </div>
                        ) : (
                            <div className="flex-1 flex flex-col items-center justify-center p-10 text-center space-y-4">
                                <div className="p-4 bg-indigo-50 rounded-lg border border-indigo-100 animate-pulse">
                                    <svg className="w-12 h-12 text-indigo-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="1" d="M12 4.354a4 4 0 110 5.292M15 21H3v-1a6 6 0 0112 0v1zm0 0h6v-1a6 6 0 00-9-5.197M13 7a4 4 0 11-8 0 4 4 0 018 0z" /></svg>
                                </div>
                                <div className="space-y-1">
                                    <h4 className="text-sm font-normal text-gray-800 uppercase tracking-normal">No Selection</h4>
                                    <p className="text-[10px] font-normal text-gray-400 max-w-[240px]">Select employees from the left panel to begin your scheduled planning.</p>
                                </div>
                                <button onClick={toggleSelectAll} className="px-6 py-2 bg-primary text-white text-[10px] font-normal rounded-lg hover:brightness-110 shadow-lg shadow-primary/20 active:scale-95 transition-all shadow-lg shadow-indigo-100">QUICK SELECT ALL</button>
                            </div>
                        )}
                    </div>
                </div>
            </div>

            <style dangerouslySetInnerHTML={{
                __html: `
                .custom-scrollbar::-webkit-scrollbar { width: 6px; height: 6px; }
                .custom-scrollbar::-webkit-scrollbar-track { background: transparent; }
                .custom-scrollbar::-webkit-scrollbar-thumb { background: #e2e8f0; border-radius: 10px; }
                .custom-scrollbar::-webkit-scrollbar-thumb:hover { background: #cbd5e1; }
                .scrollbar-hide::-webkit-scrollbar { display: none; }
            `}} />
            <ConfirmationModal
                show={confirmingAction.show}
                title={confirmingAction.title}
                message={confirmingAction.message}
                onConfirm={confirmingAction.onConfirm}
                onClose={() => setConfirmingAction(prev => ({ ...prev, show: false }))}
                type={confirmingAction.type}
                hideCancel={true}
                confirmText="OK"
            />

            {/* Conflict Override Confirmation Modal */}
            <Modal
                show={conflictModal.show}
                onClose={() => setConflictModal(prev => ({ ...prev, show: false }))}
                maxWidth="2xl"
                zIndexClass="z-[900]"
            >
                <div className="p-6 bg-white rounded-2xl shadow-xl flex flex-col gap-5">
                    {/* Header */}
                    <div className="flex items-start gap-4">
                        <div className="p-3 bg-amber-50 text-amber-600 rounded-xl border border-amber-200 flex-shrink-0">
                            <FaExclamationTriangle className="w-6 h-6" />
                        </div>
                        <div className="flex-1">
                            <h3 className="text-lg font-bold text-gray-900 flex items-center gap-2">
                                Existing Roster Schedule Detected
                            </h3>
                            <p className="text-xs text-gray-500 mt-1">
                                One or more employees already have shifts scheduled in this period. Review existing shifts below before deciding whether to override.
                            </p>
                        </div>
                    </div>

                    {/* Stats Summary */}
                    <div className="grid grid-cols-1 sm:grid-cols-3 gap-3">
                        <div className="p-3 bg-gray-50 rounded-xl border border-gray-200 text-center">
                            <div className="text-xl font-bold text-gray-800">{conflictModal.total}</div>
                            <div className="text-[11px] font-medium text-gray-500">Total Existing Shifts</div>
                        </div>
                        <div className="p-3 bg-amber-50 rounded-xl border border-amber-200 text-center">
                            <div className="text-xl font-bold text-amber-600">{conflictModal.approved}</div>
                            <div className="text-[11px] font-semibold text-amber-700">Approved (Will Reset)</div>
                        </div>
                        <div className="p-3 bg-blue-50 rounded-xl border border-blue-200 text-center">
                            <div className="text-xl font-bold text-blue-600">{conflictModal.pending}</div>
                            <div className="text-[11px] font-medium text-blue-700">Pending Approval</div>
                        </div>
                    </div>

                    {/* Warning if any shifts are already approved */}
                    {conflictModal.approved > 0 && (
                        <div className="p-3 bg-rose-50 border border-rose-200 rounded-xl text-rose-700 text-xs flex items-start gap-2.5">
                            <FaExclamationTriangle className="w-4 h-4 flex-shrink-0 mt-0.5 text-rose-600" />
                            <div>
                                <span className="font-bold">Caution:</span> {conflictModal.approved} existing shift(s) are already <strong>Approved</strong>. Overriding them will replace their timings and reset their status back to <strong>Pending Approval</strong>.
                            </div>
                        </div>
                    )}

                    {/* Conflict Items List */}
                    <div className="border border-gray-200 rounded-xl overflow-hidden">
                        <div className="bg-gray-100 px-4 py-2 border-b border-gray-200 text-[11px] font-semibold text-gray-600 uppercase tracking-wider flex justify-between">
                            <span>Conflicting Shifts</span>
                            <span>{conflictModal.conflicts?.length || 0} entries</span>
                        </div>
                        <div className="max-h-56 overflow-y-auto divide-y divide-gray-100 custom-scrollbar">
                            {(conflictModal.conflicts || []).map((item, idx) => (
                                <div key={idx} className="p-3 text-xs flex items-center justify-between hover:bg-gray-50/80 transition-colors">
                                    <div className="space-y-0.5">
                                        <div className="font-semibold text-gray-900 flex items-center gap-2">
                                            {item.employee_name}
                                            <span className="text-[10px] font-normal text-gray-400">({item.department || 'N/A'})</span>
                                        </div>
                                        <div className="text-gray-500 text-[11px]">
                                            {item.day} • {item.date || item.week_start} • Current: <span className="font-medium text-gray-700">{item.current_shift_time}</span>
                                        </div>
                                    </div>
                                    <span className={`px-2.5 py-1 rounded-full text-[10px] font-bold uppercase tracking-wider ${
                                        item.status === 'approved'
                                            ? 'bg-emerald-100 text-emerald-800'
                                            : item.status === 'rejected'
                                            ? 'bg-rose-100 text-rose-800'
                                            : 'bg-amber-100 text-amber-800'
                                    }`}>
                                        {item.status}
                                    </span>
                                </div>
                            ))}
                        </div>
                    </div>

                    {/* Action Buttons */}
                    <div className="flex items-center justify-end gap-3 pt-2">
                        <button
                            type="button"
                            disabled={isSubmitting}
                            onClick={() => setConflictModal(prev => ({ ...prev, show: false }))}
                            className="px-4 py-2 text-xs font-semibold text-gray-700 bg-gray-100 hover:bg-gray-200 rounded-xl transition-all"
                        >
                            Cancel & Review
                        </button>
                        <button
                            type="button"
                            disabled={isSubmitting}
                            onClick={() => submitRosterEntries(conflictModal.pendingEntries, true)}
                            className="px-5 py-2 text-xs font-semibold text-white bg-amber-600 hover:bg-amber-700 active:scale-95 rounded-xl shadow-md shadow-amber-600/20 transition-all flex items-center gap-1.5"
                        >
                            {isSubmitting ? 'Overriding...' : 'Confirm & Overwrite Roster'}
                        </button>
                    </div>
                </div>
            </Modal>

            <ShiftTimeClockPickerModal
                show={clockPicker.show}
                onClose={() => setClockPicker(prev => ({ ...prev, show: false }))}
                initialValue={clockPicker.initialValue}
                initialType={clockPicker.initialType}
                title={clockPicker.title}
                templates={activeShiftTemplates}
                templateSourceLabel={templateSource === 'global' ? 'Global Timings' : (branchHasCustomShifts ? 'Branch Custom Timings' : 'Global Timings')}
                onApply={applyClockPickerResult}
                onSetWeeklyOff={setClockTargetAsWeeklyOff}
            />

            {/* Weekly Off Assignment Modal inside Create Shifts */}
            <Modal
                show={weeklyOffModal.show}
                onClose={() => setWeeklyOffModal(prev => ({ ...prev, show: false }))}
                maxWidth="lg"
                zIndexClass="z-[960]"
            >
                <div className="p-5 sm:p-6 bg-white rounded-2xl shadow-xl space-y-5">
                    <div className="flex items-start justify-between border-b border-slate-100 pb-3">
                        <div className="flex items-center gap-3">
                            <div className="w-9 h-9 rounded-xl bg-amber-50 text-amber-700 border border-amber-200 flex items-center justify-center">
                                <FiCalendar className="w-4 h-4" />
                            </div>
                            <div>
                                <h3 className="text-sm font-bold text-slate-900">{weeklyOffModal.title}</h3>
                                <p className="text-[11px] text-slate-500">
                                    Applying to {weeklyOffModal.targetEmpIds.length} employee(s)
                                </p>
                            </div>
                        </div>
                        <button
                            type="button"
                            onClick={() => setWeeklyOffModal(prev => ({ ...prev, show: false }))}
                            className="p-1.5 rounded-lg text-slate-400 hover:text-slate-700 hover:bg-slate-100"
                        >
                            <FiX className="w-4 h-4" />
                        </button>
                    </div>

                    {/* Quick Presets */}
                    <div className="space-y-2">
                        <div className="flex items-center justify-between">
                            <span className="text-[10px] font-semibold text-slate-500 uppercase tracking-wider">
                                Select Weekly Off Day(s)
                            </span>
                            <div className="flex flex-wrap gap-1">
                                {[
                                    { label: 'Fri', days: ['Friday'] },
                                    { label: 'Fri + Sat', days: ['Friday', 'Saturday'] },
                                    { label: 'Sat + Sun', days: ['Saturday', 'Sunday'] },
                                    { label: 'Sun', days: ['Sunday'] },
                                ].map(preset => (
                                    <button
                                        key={preset.label}
                                        type="button"
                                        onClick={() => setWeeklyOffModal(prev => ({ ...prev, selectedDays: preset.days, mode: prev.mode === 'clear_to_default' ? 'upsert_date' : prev.mode }))}
                                        className="px-2 py-0.5 rounded-md border border-slate-200 bg-slate-50 hover:bg-amber-50 hover:border-amber-200 text-[10px] font-medium text-slate-700"
                                    >
                                        {preset.label}
                                    </button>
                                ))}
                            </div>
                        </div>

                        <div className="grid grid-cols-7 gap-1.5">
                            {WEEK_DAYS.map(dayName => {
                                const selected = weeklyOffModal.mode !== 'clear_to_default' && weeklyOffModal.selectedDays.includes(dayName);
                                return (
                                    <button
                                        key={dayName}
                                        type="button"
                                        onClick={() => toggleWeeklyOffModalDay(dayName)}
                                        className={`py-2 rounded-xl border text-xs font-semibold transition-all ${
                                            selected
                                                ? 'bg-amber-600 text-white border-amber-600 shadow-sm'
                                                : 'bg-slate-50 text-slate-700 border-slate-200 hover:border-amber-300'
                                        }`}
                                    >
                                        {dayName.slice(0, 3)}
                                    </button>
                                );
                            })}
                        </div>
                    </div>

                    {/* Scope Selector */}
                    <div className="space-y-2">
                        <span className="text-[10px] font-semibold text-slate-500 uppercase tracking-wider block">
                            Where should this change apply?
                        </span>
                        <div className={`grid ${canManageWeeklyOffs ? 'grid-cols-1 sm:grid-cols-2' : 'grid-cols-1'} gap-2.5`}>
                            <button
                                type="button"
                                onClick={() => setWeeklyOffModal(prev => ({ ...prev, scope: 'roster_only', mode: 'upsert_date' }))}
                                className={`p-3 rounded-xl border text-left transition-all ${
                                    weeklyOffModal.scope === 'roster_only'
                                        ? 'bg-amber-50/70 border-amber-400 ring-2 ring-amber-400/20'
                                        : 'bg-white border-slate-200 hover:border-slate-300'
                                }`}
                            >
                                <div className="text-xs font-bold text-slate-900">This Roster Only</div>
                                <p className="text-[11px] text-slate-500 mt-0.5">
                                    Updates only this week&apos;s roster, export, attendance &amp; payroll without altering the permanent staff schedule.
                                </p>
                            </button>

                            {canManageWeeklyOffs && (
                                <button
                                    type="button"
                                    onClick={() => setWeeklyOffModal(prev => ({ ...prev, scope: 'schedule' }))}
                                    className={`p-3 rounded-xl border text-left transition-all ${
                                        weeklyOffModal.scope === 'schedule'
                                            ? 'bg-indigo-50/70 border-indigo-400 ring-2 ring-indigo-400/20'
                                            : 'bg-white border-slate-200 hover:border-slate-300'
                                    }`}
                                >
                                    <div className="text-xs font-bold text-slate-900">Update Staff Schedule</div>
                                    <p className="text-[11px] text-slate-500 mt-0.5">
                                        Updates permanent employee weekly offs from the effective date across all future rosters, exports &amp; reports.
                                    </p>
                                </button>
                            )}
                        </div>
                    </div>

                    {/* Permanent schedule options */}
                    {canManageWeeklyOffs && weeklyOffModal.scope === 'schedule' && (
                        <div className="grid grid-cols-1 sm:grid-cols-2 gap-3 p-3 rounded-xl bg-slate-50 border border-slate-200">
                            <div>
                                <label className="block text-[10px] font-semibold text-slate-500 uppercase mb-1">
                                    Effective From
                                </label>
                                <input
                                    type="date"
                                    value={weeklyOffModal.effectiveDate}
                                    onChange={e => setWeeklyOffModal(prev => ({ ...prev, effectiveDate: e.target.value }))}
                                    disabled={weeklyOffModal.mode === 'clear_to_default'}
                                    className="w-full rounded-lg border-slate-200 bg-white px-3 py-1.5 text-xs text-slate-800"
                                />
                            </div>
                            <div>
                                <label className="block text-[10px] font-semibold text-slate-500 uppercase mb-1">
                                    History Mode
                                </label>
                                <select
                                    value={weeklyOffModal.mode}
                                    onChange={e => setWeeklyOffModal(prev => ({ ...prev, mode: e.target.value }))}
                                    className="w-full rounded-lg border-slate-200 bg-white px-3 py-1.5 text-xs text-slate-800"
                                >
                                    <option value="upsert_date">Add / Update for Effective Date</option>
                                    <option value="replace_all">Replace All Overrides</option>
                                    <option value="clear_to_default">Reset to Branch / Global Default</option>
                                </select>
                            </div>
                        </div>
                    )}

                    <div className="flex items-center justify-end gap-2.5 pt-2 border-t border-slate-100">
                        <button
                            type="button"
                            onClick={() => setWeeklyOffModal(prev => ({ ...prev, show: false }))}
                            className="px-4 py-2 rounded-xl border border-slate-200 bg-white text-xs font-semibold text-slate-600 hover:bg-slate-50"
                        >
                            Cancel
                        </button>
                        <button
                            type="button"
                            disabled={weeklyOffModal.mode !== 'clear_to_default' && weeklyOffModal.selectedDays.length === 0}
                            onClick={applyWeeklyOffModal}
                            className="inline-flex items-center gap-1.5 px-5 py-2 rounded-xl bg-amber-600 hover:bg-amber-700 disabled:opacity-50 text-xs font-semibold text-white shadow-md shadow-amber-600/20"
                        >
                            <FiCheck className="w-3.5 h-3.5" />
                            Apply to Roster
                        </button>
                    </div>
                </div>
            </Modal>
        </AuthenticatedLayout>
    );
}