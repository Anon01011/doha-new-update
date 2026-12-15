import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { useState, useEffect, useRef, useMemo } from 'react';
import Avatar from '@/Components/Avatar';
import ConfirmationModal from '@/Components/ConfirmationModal';
import Modal from '@/Components/Modal';
import ShiftTimeClockPickerModal from '@/Components/ShiftTimeClockPickerModal';
import { isEmployeeWeeklyOff } from '@/helpers/weeklyOff';
import { hasPermission } from '@/helpers/permissions';
import { FiCopy, FiCheck, FiInfo, FiClock, FiCalendar } from 'react-icons/fi';
import { FaExclamationTriangle } from 'react-icons/fa';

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

function getMonthDays(year, month) {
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
}

function getDaysInRange(startDate, endDate) {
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
}

export default function Index({
    companies = [],
    departments: initialDepartments = [],
    employees: initialEmployees = [],
    rosters: initialRosters = [],
    week_start,
    company_id,
    department_id,
    shiftTemplates: initialShiftTemplates = {},
    globalShiftTemplates: initialGlobalShiftTemplates = {},
    branchHasCustomShifts: initialBranchHasCustomShifts = false,
    shiftTypes = [],
    userRole = 'admin',
    canApprove = false,
    canManageRosters = false,
    multiCompanyMode = false,
    assignedCompanyIds = [],
    weekApprovalStatus: initialWeekApprovalStatus = null,
}) {
    const isEmployee = userRole === 'employee';
    const isShiftManager = userRole === 'shift-manager';
    const isManagerRole = canManageRosters || userRole === 'admin' || userRole === 'hr' || userRole === 'manager' || isShiftManager;
    const [viewMode, setViewMode] = useState('week');
    const [selectedCompany, setSelectedCompany] = useState(company_id || '');
    const [selectedDepartment, setSelectedDepartment] = useState(department_id || '');
    const [isLoading, setIsLoading] = useState(false);

    // Dynamic runtime states for smooth non-reloading data updates
    const [employees, setEmployees] = useState(initialEmployees || []);
    const [rosters, setRosters] = useState(initialRosters || []);
    const [departments, setDepartments] = useState(initialDepartments || []);
    const [shiftTemplates, setShiftTemplates] = useState(initialShiftTemplates || {});
    const [globalShiftTemplates, setGlobalShiftTemplates] = useState(initialGlobalShiftTemplates || {});
    const [branchHasCustomShifts, setBranchHasCustomShifts] = useState(Boolean(initialBranchHasCustomShifts));
    const [templateSource, setTemplateSource] = useState(initialBranchHasCustomShifts ? 'branch' : 'global');
    const [showClockPickerModal, setShowClockPickerModal] = useState(false);
    const [weekApprovalStatus, setWeekApprovalStatus] = useState(initialWeekApprovalStatus || null);

    // Sync state with incoming Inertia props
    useEffect(() => { setEmployees(initialEmployees || []); }, [initialEmployees]);
    useEffect(() => { setRosters(initialRosters || []); }, [initialRosters]);
    useEffect(() => { setDepartments(initialDepartments || []); }, [initialDepartments]);
    useEffect(() => { setShiftTemplates(initialShiftTemplates || {}); }, [initialShiftTemplates]);
    useEffect(() => { setGlobalShiftTemplates(initialGlobalShiftTemplates || {}); }, [initialGlobalShiftTemplates]);
    useEffect(() => {
        const hasCustom = Boolean(initialBranchHasCustomShifts);
        setBranchHasCustomShifts(hasCustom);
        setTemplateSource(hasCustom ? 'branch' : 'global');
    }, [initialBranchHasCustomShifts]);
    useEffect(() => { setWeekApprovalStatus(initialWeekApprovalStatus || null); }, [initialWeekApprovalStatus]);

    const activeShiftTemplates = useMemo(() => {
        if (templateSource === 'global' && Object.keys(globalShiftTemplates || {}).length > 0) {
            return globalShiftTemplates;
        }
        return shiftTemplates || {};
    }, [templateSource, globalShiftTemplates, shiftTemplates]);
    const [showAdvancedActions, setShowAdvancedActions] = useState(false);
    const toolkitRef = useRef(null);
    const [searchTerm, setSearchTerm] = useState('');

    useEffect(() => {
        const handleClickOutside = (e) => {
            if (toolkitRef.current && !toolkitRef.current.contains(e.target)) {
                setShowAdvancedActions(false);
            }
        };
        document.addEventListener('mousedown', handleClickOutside);
        return () => document.removeEventListener('mousedown', handleClickOutside);
    }, []);

    // Modal State
    const [showEditModal, setShowEditModal] = useState(false);
    const [showTemplateModal, setShowTemplateModal] = useState(false);
    const [copiedRoster, setCopiedRoster] = useState(false);
    const [editingRoster, setEditingRoster] = useState(null);
    const [isSaving, setIsSaving] = useState(false);
    const [editForm, setEditForm] = useState({
        shift_time: '',
        shift_type: '',
        designation: '',
        notes: ''
    });

    // Duplicate week conflict state
    const [duplicateConflictModal, setDuplicateConflictModal] = useState({
        show: false,
        targetWeek: '',
        approved: 0,
        pending: 0,
        total: 0,
    });

    const [confirmingAction, setConfirmingAction] = useState({
        show: false,
        title: '',
        message: '',
        onConfirm: () => { },
        type: 'danger',
        processing: false,
        hideCancel: false,
        confirmText: 'Confirm'
    });

    const [rejectionModal, setRejectionModal] = useState({
        show: false,
        reason: '',
        processing: false
    });

    const copyToClipboard = (text) => {
        navigator.clipboard.writeText(text);
        setCopiedRoster(true);
        setTimeout(() => setCopiedRoster(false), 2000);
    };

    // Date states
    const [weekStart, setWeekStart] = useState(week_start || (() => {
        const today = new Date();
        today.setHours(0, 0, 0, 0);
        const day = today.getDay(), diff = today.getDate() - day + (day === 0 ? -6 : 1);
        return formatDate(new Date(today.setDate(diff)));
    })());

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

    // Ref to track previous parameters and initial mount
    const prevParamsRef = useRef();
    const isInitialMount = useRef(true);

    // Get days based on view mode
    const days = useMemo(() => {
        if (viewMode === 'week') return getWeekDays(weekStart);
        if (viewMode === 'month') return getMonthDays(monthYear.year, monthYear.month);
        if (viewMode === 'custom') return getDaysInRange(customStart, customEnd);
        return [];
    }, [viewMode, weekStart, monthYear, customStart, customEnd]);

    // Build a map: {employee_id}_{date} => roster
    const rosterMap = useMemo(() => {
        const map = {};
        if (rosters && Array.isArray(rosters)) {
            rosters.forEach(r => {
                if (r && r.employee_id && r.date) {
                    map[`${r.employee_id}_${r.date}`] = r;
                }
            });
        }
        return map;
    }, [rosters]);

    const filteredEmployees = useMemo(() => {
        return employees.filter(emp => (
            (!selectedCompany || emp.company_id == selectedCompany) &&
            (!selectedDepartment || emp.department_id == selectedDepartment) &&
            (emp.name.toLowerCase().includes(searchTerm.toLowerCase()) ||
                (emp.designation && emp.designation.toLowerCase().includes(searchTerm.toLowerCase())))
        ));
    }, [employees, selectedCompany, selectedDepartment, searchTerm]);

    const updateRoster = async (params) => {
        const paramsString = JSON.stringify(params);
        if (prevParamsRef.current === paramsString) return;
        prevParamsRef.current = paramsString;

        setIsLoading(true);
        try {
            const res = await window.axios.get(route('shift-rosters.index'), {
                params,
                headers: { 'Accept': 'application/json' }
            });

            if (res.data) {
                if (res.data.employees) setEmployees(res.data.employees);
                if (res.data.rosters) setRosters(res.data.rosters);
                if (res.data.departments) setDepartments(res.data.departments);
                if (res.data.weekApprovalStatus !== undefined) setWeekApprovalStatus(res.data.weekApprovalStatus);
                if (res.data.shiftTemplates) setShiftTemplates(res.data.shiftTemplates);
                if (res.data.globalShiftTemplates) setGlobalShiftTemplates(res.data.globalShiftTemplates);
                if (res.data.branchHasCustomShifts !== undefined) {
                    const hasCustom = Boolean(res.data.branchHasCustomShifts);
                    setBranchHasCustomShifts(hasCustom);
                    setTemplateSource(hasCustom ? 'branch' : 'global');
                }

                // Update URL query parameters silently without refreshing page
                if (typeof window !== 'undefined' && window.history) {
                    const url = new URL(window.location.href);
                    Object.keys(params).forEach(k => {
                        if (params[k] !== undefined && params[k] !== null && params[k] !== '') {
                            url.searchParams.set(k, params[k]);
                        } else {
                            url.searchParams.delete(k);
                        }
                    });
                    window.history.replaceState({}, '', url.toString());
                }
            }
        } catch (error) {
            console.error('Error fetching shift roster runtime data:', error);
            // Fallback to Inertia visit if axios fails
            router.get(route('shift-rosters.index'), params, {
                preserveState: true,
                replace: true,
            });
        } finally {
            setIsLoading(false);
        }
    };

    useEffect(() => {
        const params = { company_id: selectedCompany };
        if (selectedDepartment) params.department_id = selectedDepartment;
        if (viewMode === 'week') params.week_start = weekStart;
        if (viewMode === 'month') {
            params.month = monthYear.month;
            params.year = monthYear.year;
        }
        if (viewMode === 'custom') {
            params.start_date = customStart;
            params.end_date = customEnd;
        }

        if (isInitialMount.current) {
            isInitialMount.current = false;
            prevParamsRef.current = JSON.stringify(params);
            return;
        }

        updateRoster(params);
    }, [selectedCompany, selectedDepartment, weekStart, viewMode, monthYear, customStart, customEnd]);

    const handleWeekChange = (direction) => {
        const d = new Date(weekStart + 'T00:00:00');
        d.setDate(d.getDate() + direction * 7);
        setWeekStart(formatDate(d));
    };

    const handleMonthChange = (direction) => {
        const newMonth = monthYear.month + direction;
        if (newMonth < 0) {
            setMonthYear({ year: monthYear.year - 1, month: 11 });
        } else if (newMonth > 11) {
            setMonthYear({ year: monthYear.year + 1, month: 0 });
        } else {
            setMonthYear({ ...monthYear, month: newMonth });
        }
    };

    // Modal Handlers
    const handleOpenEdit = (roster, employee, dayObj) => {
        if (isEmployee) return;

        setEditingRoster({
            ...roster,
            employee: employee,
            date: dayObj.date,
            day: dayObj.day
        });

        setEditForm({
            shift_time: roster?.shift_time || '',
            shift_type: roster?.shift_type || '',
            designation: roster?.designation || employee.designation || '',
            notes: roster?.notes || ''
        });

        setShowEditModal(true);
    };

    const handleSaveShift = () => {
        if (!editingRoster) return;
        setIsSaving(true);

        const targetDate = editingRoster.date;
        let calculatedWeekStart = editingRoster.week_start || weekStart;
        if (targetDate) {
            const d = new Date(targetDate + 'T00:00:00');
            const dayOfWeek = d.getDay();
            const diff = d.getDate() - dayOfWeek + (dayOfWeek === 0 ? -6 : 1);
            const mon = new Date(d);
            mon.setDate(diff);
            calculatedWeekStart = formatDate(mon);
        }

        const data = {
            ...editForm,
            employee_id: editingRoster.employee_id || editingRoster.employee.id,
            company_id: selectedCompany || editingRoster.employee.company_id,
            week_start: calculatedWeekStart,
            day: editingRoster.day
        };

        const options = {
            onSuccess: () => {
                setShowEditModal(false);
                setEditingRoster(null);
            },
            onFinish: () => setIsSaving(false),
            preserveState: true
        };

        if (editingRoster.id) {
            router.put(route('shift-rosters.update', editingRoster.id), data, options);
        } else {
            router.post(route('shift-rosters.createShift'), data, options);
        }
    };

    const handleDeleteShift = () => {
        if (!editingRoster?.id) return;
        setConfirmingAction({
            show: true,
            title: 'Delete Shift',
            message: 'Are you sure you want to permanently delete this shift?',
            type: 'danger',
            onConfirm: () => {
                setConfirmingAction(prev => ({ ...prev, processing: true }));
                router.delete(route('shift-rosters.destroy', editingRoster.id), {
                    onSuccess: () => {
                        setShowEditModal(false);
                        setConfirmingAction(prev => ({ ...prev, show: false }));
                    },
                    onFinish: () => setConfirmingAction(prev => ({ ...prev, processing: false }))
                });
            }
        });
    };

    const applyTemplate = (key) => {
        const template = activeShiftTemplates[key];
        if (template) {
            setEditForm(prev => ({
                ...prev,
                shift_time: template.time,
                shift_type: template.type
            }));
        }
    };

    // Advanced Actions
    const [showDuplicateModal, setShowDuplicateModal] = useState(false);
    const [targetDuplicateDate, setTargetDuplicateDate] = useState('');

    // Target week preview calculation for cloning
    const targetMondayPreview = useMemo(() => {
        if (!targetDuplicateDate) return null;
        try {
            const d = new Date(targetDuplicateDate + 'T00:00:00');
            const day = d.getDay();
            const diff = d.getDate() - day + (day === 0 ? -6 : 1);
            const mon = new Date(d.setDate(diff));
            const sun = new Date(mon);
            sun.setDate(mon.getDate() + 6);
            const monFormatted = formatDate(mon);
            return {
                monFormatted,
                startDateLabel: mon.toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' }),
                endDateLabel: sun.toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' }),
                fullRangeLabel: `${mon.toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric' })} – ${sun.toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric', year: 'numeric' })}`,
                isSameAsSource: monFormatted === weekStart
            };
        } catch (_) {
            return null;
        }
    }, [targetDuplicateDate, weekStart]);

    const sourceWeekDetails = useMemo(() => {
        if (!weekStart) return { label: '', shiftsCount: 0, empCount: 0 };
        const mon = new Date(weekStart + 'T00:00:00');
        const sun = new Date(mon);
        sun.setDate(mon.getDate() + 6);
        const label = `${mon.toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric' })} – ${sun.toLocaleDateString('en-US', { weekday: 'short', month: 'short', day: 'numeric', year: 'numeric' })}`;
        const shiftsCount = weekApprovalStatus?.total || (Array.isArray(rosters) ? rosters.length : 0);
        const empCount = Array.isArray(employees) ? employees.length : 0;
        return { label, shiftsCount, empCount };
    }, [weekStart, weekApprovalStatus, rosters, employees]);

    const handleDuplicateWeek = () => {
        setShowDuplicateModal(true);
    };

    const confirmDuplicateWeek = async (forceOverride = false) => {
        if (!targetDuplicateDate) {
            setConfirmingAction({
                show: true,
                title: 'Date Required',
                message: 'Please select a target week to duplicate shifts to.',
                type: 'warning',
                hideCancel: true,
                confirmText: 'OK',
                onConfirm: () => setConfirmingAction(prev => ({ ...prev, show: false }))
            });
            return;
        }

        // Snap to Monday
        const d = new Date(targetDuplicateDate + 'T00:00:00');
        const day = d.getDay();
        const diff = d.getDate() - day + (day === 0 ? -6 : 1);
        const mondayDate = formatDate(new Date(d.setDate(diff)));

        // Prevent duplicating a week onto itself
        if (mondayDate === weekStart) {
            setConfirmingAction({
                show: true,
                title: 'Invalid Target',
                message: 'The target week is the same as the source week. Please choose a different week.',
                type: 'warning',
                hideCancel: true,
                confirmText: 'OK',
                onConfirm: () => setConfirmingAction(prev => ({ ...prev, show: false }))
            });
            return;
        }

        // If not forcing override, check if target week already has shifts
        if (!forceOverride) {
            try {
                const res = await window.axios.post(route('shift-rosters.duplicateWeek'), {
                    source_week: weekStart,
                    target_week: mondayDate,
                    company_id: selectedCompany,
                    department_id: selectedDepartment || null,
                    check_conflicts: true
                });
                if (res?.data?.has_conflicts) {
                    setShowDuplicateModal(false);
                    setDuplicateConflictModal({
                        show: true,
                        targetWeek: mondayDate,
                        approved: res.data.approved_count || 0,
                        pending: res.data.pending_count || 0,
                        total: res.data.total_conflicts || 0,
                    });
                    return;
                }
            } catch (_) {
                // If check fails, proceed with duplicate anyway (fail-open)
            }
        }

        setIsSaving(true);
        router.post(route('shift-rosters.duplicateWeek'), {
            source_week: weekStart,
            target_week: mondayDate,
            company_id: selectedCompany,
            department_id: selectedDepartment || null,
            confirm_override: forceOverride,
        }, {
            onSuccess: () => {
                setShowDuplicateModal(false);
                setDuplicateConflictModal(prev => ({ ...prev, show: false }));
                setTargetDuplicateDate('');
                setConfirmingAction({
                    show: true,
                    title: 'Schedule Duplicated',
                    message: `Roster cloned successfully to week starting ${mondayDate}!`,
                    type: 'success',
                    hideCancel: true,
                    confirmText: 'Great',
                    onConfirm: () => setConfirmingAction(prev => ({ ...prev, show: false }))
                });
            },
            onFinish: () => setIsSaving(false)
        });
    };

    const handleExport = () => {
        const exportCompanyId = selectedCompany || (companies.length === 1 ? companies[0].id : '');
        if (!exportCompanyId) {
            setConfirmingAction({
                show: true,
                title: 'Branch Required',
                message: 'Please select a branch/Company from the filter above before exporting the weekly roster.',
                type: 'warning',
                hideCancel: true,
                confirmText: 'Got It',
                onConfirm: () => setConfirmingAction(prev => ({ ...prev, show: false }))
            });
            return;
        }

        const baseDateStr = viewMode === 'month'
            ? formatDate(new Date(monthYear.year, monthYear.month, 1))
            : viewMode === 'custom'
                ? customStart
                : weekStart;
        const refDate = new Date(baseDateStr + 'T00:00:00');
        const dayIdx = refDate.getDay();
        const diff = refDate.getDate() - dayIdx + (dayIdx === 0 ? -6 : 1);
        const mondayDate = new Date(refDate);
        mondayDate.setDate(diff);
        const exportWeekStart = formatDate(mondayDate);

        let baseUrl = '/shift-rosters/export-week';
        try {
            if (typeof route === 'function') {
                if (route().has('shift-rosters.exportWeek')) {
                    baseUrl = route('shift-rosters.exportWeek');
                } else if (route().has('shift-rosters.export-week')) {
                    baseUrl = route('shift-rosters.export-week');
                }
            }
        } catch (e) {
            baseUrl = '/shift-rosters/export-week';
        }

        let url = `${baseUrl}?week_start=${encodeURIComponent(exportWeekStart)}&company_id=${encodeURIComponent(exportCompanyId)}&_t=${Date.now()}`;
        if (selectedDepartment) {
            url += `&department_id=${encodeURIComponent(selectedDepartment)}`;
        }
        window.location.assign(url);
    };

    const handleSendEmails = () => {
        // Block broadcast if there are no shifts or roster is not fully approved
        if (!weekApprovalStatus || !weekApprovalStatus.all_approved) {
            setConfirmingAction({
                show: true,
                title: 'Broadcast Blocked: Approval Required',
                message: !weekApprovalStatus
                    ? 'No roster data found for this week. Please create and approve a roster before broadcasting.'
                    : weekApprovalStatus.has_pending
                        ? `This roster has ${weekApprovalStatus.pending} pending shift entries. It must be approved by HR or a Manager before broadcasting to employees.`
                        : 'This roster has rejected entries or is not yet approved. Please revise and approve the roster before broadcasting.',
                type: 'warning',
                hideCancel: true,
                confirmText: 'Understood',
                onConfirm: () => setConfirmingAction(prev => ({ ...prev, show: false }))
            });
            return;
        }

        setConfirmingAction({
            show: true,
            title: 'Send Notifications',
            message: 'Are you sure you want to broadcast shift notifications to all assigned employees?',
            type: 'info',
            onConfirm: () => {
                setConfirmingAction(prev => ({ ...prev, processing: true }));
                window.axios.post(route('shift-rosters.sendEmails'), {
                    company_id: selectedCompany,
                    week_start: weekStart,
                    department_id: selectedDepartment || null
                })
                    .then(res => {
                        setConfirmingAction({
                            show: true,
                            title: 'Success',
                            message: res.data.message,
                            type: 'success',
                            hideCancel: true,
                            confirmText: 'OK',
                            onConfirm: () => setConfirmingAction(prev => ({ ...prev, show: false }))
                        });
                    })
                    .catch(error => {
                        if (error.response && error.response.status === 422 && error.response.data.missing_integration) {
                            setConfirmingAction({
                                show: true,
                                title: 'Configuration Required',
                                message: error.response.data.message,
                                type: 'warning',
                                hideCancel: false,
                                confirmText: 'Configure Integrations',
                                onConfirm: () => {
                                    setConfirmingAction(prev => ({ ...prev, show: false }));
                                    router.get(route('settings.integrations'));
                                }
                            });
                        } else {
                            setConfirmingAction({
                                show: true,
                                title: 'Error',
                                message: error.response?.data?.message || 'An unexpected error occurred while sending notifications.',
                                type: 'danger',
                                hideCancel: true,
                                confirmText: 'Close',
                                onConfirm: () => setConfirmingAction(prev => ({ ...prev, show: false }))
                            });
                        }
                    })
                    .finally(() => setConfirmingAction(prev => ({ ...prev, processing: false })));
            }
        });
    };

    const handleApproveRoster = () => {
        setConfirmingAction({
            show: true,
            title: 'Approve Shift Roster',
            message: `Are you sure you want to approve this shift roster (${weekApprovalStatus?.total || 0} shifts)? Once approved, you or your managers can broadcast alerts to employees.`,
            type: 'info',
            confirmText: 'Approve Roster',
            onConfirm: () => {
                setConfirmingAction(prev => ({ ...prev, processing: true }));
                router.post(route('shift-rosters.approve'), {
                    company_id: selectedCompany,
                    week_start: weekStart,
                    department_id: selectedDepartment || null
                }, {
                    preserveScroll: true,
                    onSuccess: () => {
                        setConfirmingAction(prev => ({ ...prev, show: false, processing: false }));
                    },
                    onError: () => {
                        setConfirmingAction(prev => ({ ...prev, processing: false }));
                    }
                });
            }
        });
    };

    const handleRejectRoster = () => {
        setRejectionModal({
            show: true,
            reason: '',
            processing: false
        });
    };

    const submitRejection = () => {
        setRejectionModal(prev => ({ ...prev, processing: true }));
        router.post(route('shift-rosters.reject'), {
            company_id: selectedCompany,
            week_start: weekStart,
            department_id: selectedDepartment || null,
            rejection_reason: rejectionModal.reason || null
        }, {
            preserveScroll: true,
            onSuccess: () => {
                setRejectionModal({ show: false, reason: '', processing: false });
            },
            onError: () => {
                setRejectionModal(prev => ({ ...prev, processing: false }));
            }
        });
    };

    const handleResetToPending = () => {
        setConfirmingAction({
            show: true,
            title: 'Reset Roster to Pending',
            message: 'Are you sure you want to reset this roster back to pending? This will allow edits and require re-approval before broadcasting.',
            type: 'warning',
            confirmText: 'Reset to Pending',
            onConfirm: () => {
                setConfirmingAction(prev => ({ ...prev, processing: true }));
                router.post(route('shift-rosters.resetToPending'), {
                    company_id: selectedCompany,
                    week_start: weekStart,
                    department_id: selectedDepartment || null
                }, {
                    preserveScroll: true,
                    onSuccess: () => {
                        setConfirmingAction(prev => ({ ...prev, show: false, processing: false }));
                    },
                    onError: () => {
                        setConfirmingAction(prev => ({ ...prev, processing: false }));
                    }
                });
            }
        });
    };

    const getViewModeLabel = () => {
        if (viewMode === 'week') return `${days[0]?.label} - ${days[days.length - 1]?.label}`;
        if (viewMode === 'month') return new Date(monthYear.year, monthYear.month).toLocaleDateString('en-US', { month: 'long', year: 'numeric' });
        return `${days[0]?.label} - ${days[days.length - 1]?.label}`;
    };

    const selectedCompanyObj = companies.find(c => c.id == selectedCompany);
    const selectedCompanySlug = selectedCompanyObj ? selectedCompanyObj.slug : '';

    const { auth, appSettings } = usePage().props;
    const currentUser = auth?.user || {};
    const canBulkWeeklyOff = !isEmployee && hasPermission(currentUser, 'manage-bulk-weekly-off');
    const bulkWeeklyOffHref = route('employees.index', {
        bulk_mode: 'weekly_off',
        ...(selectedCompany ? { company_id: selectedCompany } : {}),
        ...(selectedDepartment ? { department_id: selectedDepartment } : {}),
    });

    const todayDate = formatDate(new Date());
    const myRosters = useMemo(() => {
        if (!isEmployee) return [];
        return days.map(day => rosterMap[`${currentUser.employee_id}_${day.date}`]).filter(Boolean);
    }, [days, rosterMap, currentUser.employee_id, isEmployee]);

    return (
        <AuthenticatedLayout>
            <>
                <Head title="Shift Roster" />

                <div className="w-full mx-auto p-3 sm:p-6 lg:p-8 space-y-4 sm:space-y-6 bg-gray-50/50 min-h-screen">

                    {/* 1. Employee "My Schedule" Hero Section */}
                    {isEmployee && myRosters.length > 0 && (
                        <div className="grid grid-cols-1 md:grid-cols-4 gap-3 sm:gap-4 animate-in slide-in-from-bottom-4 duration-500">
                            <div className="md:col-span-1 bg-gradient-to-br from-indigo-600 to-violet-700 p-5 sm:p-6 rounded-2xl text-white shadow-xl shadow-indigo-100 flex flex-col justify-between relative overflow-hidden group">
                                <div className="absolute -top-10 -right-10 w-40 h-40 bg-white/10 rounded-full blur-3xl group-hover:scale-110 transition-transform duration-700 pointer-events-none"></div>
                                <div className="relative z-10">
                                    <span className="text-[10px] font-normal uppercase tracking-normal opacity-80">Personal Outlook</span>
                                    <h3 className="text-xl sm:text-2xl font-normal mt-1 leading-tight">Your Upcoming <br className="hidden sm:inline" />Shifts</h3>
                                </div>
                                <div className="relative z-10 mt-4 sm:mt-6 flex items-baseline gap-1.5">
                                    <span className="text-3xl sm:text-4xl font-normal">{myRosters.length}</span>
                                    <span className="text-xs sm:text-sm font-normal opacity-80 uppercase tracking-normal">Active Shifts</span>
                                </div>
                            </div>

                            <div className="md:col-span-3 flex gap-3 sm:gap-4 overflow-x-auto pb-2 custom-scrollbar no-bg-on-scroll">
                                {days.map(day => {
                                    const roster = rosterMap[`${currentUser.employee_id}_${day.date}`];
                                    const isToday = day.date === todayDate;
                                    return (
                                        <div key={day.date} className={`min-w-[160px] sm:min-w-[200px] flex-shrink-0 p-4 sm:p-5 rounded-2xl border transition-all duration-300 flex flex-col justify-between ${isToday
                                            ? 'bg-white border-indigo-200 shadow-xl shadow-indigo-50/50 ring-2 sm:ring-4 ring-indigo-50/50'
                                            : 'bg-white/60 border-gray-100 hover:bg-white hover:border-gray-200'
                                            }`}>
                                            <div>
                                                <div className="flex justify-between items-start">
                                                    <span className={`text-[9px] sm:text-[10px] font-normal uppercase tracking-normal ${isToday ? 'text-indigo-600' : 'text-gray-400'}`}>
                                                        {day.day}
                                                    </span>
                                                    {isToday && <span className="bg-primary text-[8px] font-normal text-white px-2 py-0.5 rounded-full uppercase tracking-normal">Today</span>}
                                                </div>
                                                <p className="text-xs sm:text-sm font-normal text-gray-800 mt-1">{day.label}</p>
                                            </div>

                                            <div className="mt-3 sm:mt-4">
                                                {roster ? (
                                                    <div className="space-y-1">
                                                        <p className="text-base sm:text-lg font-normal text-indigo-700 tracking-normal leading-none">{roster.shift_time}</p>
                                                        <p className="text-[9px] font-normal text-gray-400 uppercase tracking-normal">{roster.shift_type || 'General'}</p>
                                                    </div>
                                                ) : (
                                                    <div className="py-2 px-3 bg-gray-50 rounded-lg border border-dashed border-gray-200">
                                                        <span className="text-[9px] sm:text-[10px] font-normal text-gray-400 italic">No assigned shift</span>
                                                    </div>
                                                )}
                                            </div>
                                        </div>
                                    );
                                })}
                            </div>
                        </div>
                    )}

                    {/* 2. Approval Status Banner */}
                    {!isEmployee && weekApprovalStatus && weekApprovalStatus.total > 0 && (
                        <div className={`p-4 rounded-xl border transition-all duration-300 relative z-40 flex flex-col md:flex-row md:items-center justify-between gap-3 shadow-md ${
                            weekApprovalStatus.all_approved
                                ? 'bg-gradient-to-r from-emerald-50 via-teal-50 to-white border-emerald-200 shadow-emerald-100/40'
                                : weekApprovalStatus.has_rejected
                                ? 'bg-gradient-to-r from-rose-50 via-red-50 to-white border-rose-200 shadow-rose-100/40'
                                : 'bg-gradient-to-r from-amber-50 via-yellow-50 to-white border-amber-200 shadow-amber-100/40'
                        }`}>
                            <div className="flex items-start md:items-center gap-3">
                                <div className={`w-10 h-10 rounded-xl flex items-center justify-center shrink-0 ${
                                    weekApprovalStatus.all_approved
                                        ? 'bg-emerald-500 text-white shadow-lg shadow-emerald-200'
                                        : weekApprovalStatus.has_rejected
                                        ? 'bg-rose-500 text-white shadow-lg shadow-rose-200'
                                        : 'bg-amber-500 text-white shadow-lg shadow-amber-200'
                                }`}>
                                    {weekApprovalStatus.all_approved ? (
                                        <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2.5" d="M5 13l4 4L19 7" /></svg>
                                    ) : weekApprovalStatus.has_rejected ? (
                                        <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2.5" d="M6 18L18 6M6 6l12 12" /></svg>
                                    ) : (
                                        <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2.5" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z" /></svg>
                                    )}
                                </div>
                                <div>
                                    <div className="flex items-center gap-2 flex-wrap">
                                        <span className={`text-[10px] font-bold uppercase tracking-wider px-2 py-0.5 rounded-full ${
                                            weekApprovalStatus.all_approved
                                                ? 'bg-emerald-100 text-emerald-800'
                                                : weekApprovalStatus.has_rejected
                                                ? 'bg-rose-100 text-rose-800'
                                                : 'bg-amber-100 text-amber-800'
                                        }`}>
                                            {weekApprovalStatus.all_approved
                                                ? 'Roster Approved'
                                                : weekApprovalStatus.has_rejected
                                                ? 'Roster Rejected'
                                                : 'Pending Approval'}
                                        </span>
                                        <span className="text-xs font-semibold text-gray-800">
                                            {weekApprovalStatus.approved} / {weekApprovalStatus.total} Shifts Approved
                                        </span>
                                        {weekApprovalStatus.pending > 0 && (
                                            <span className="text-[10px] text-amber-700 font-medium bg-amber-100/70 px-2 py-0.5 rounded">
                                                {weekApprovalStatus.pending} pending
                                            </span>
                                        )}
                                        {weekApprovalStatus.rejected > 0 && (
                                            <span className="text-[10px] text-rose-700 font-medium bg-rose-100/70 px-2 py-0.5 rounded">
                                                {weekApprovalStatus.rejected} rejected
                                            </span>
                                        )}
                                    </div>
                                    <p className="text-xs text-gray-600 mt-1">
                                        {weekApprovalStatus.all_approved ? (
                                            <>Approved {weekApprovalStatus.approved_by_name ? `by ${weekApprovalStatus.approved_by_name}` : ''} {weekApprovalStatus.approved_at ? `on ${weekApprovalStatus.approved_at}` : ''}. Broadcast to employees is unlocked.</>
                                        ) : weekApprovalStatus.has_rejected ? (
                                            <>Roster was rejected: <span className="font-medium text-rose-700">{weekApprovalStatus.rejection_reason || 'Revisions required'}</span>. Please adjust schedule and resubmit.</>
                                        ) : (
                                            <>Roster is pending sign-off by HR or Manager. Broadcasting to employees is blocked until approved.</>
                                        )}
                                    </p>
                                </div>
                            </div>

                            {/* Approval Action Buttons */}
                            <div className="flex items-center gap-2 self-end md:self-center shrink-0">
                                {canApprove && (weekApprovalStatus.has_pending || weekApprovalStatus.has_rejected) && (
                                    <button
                                        onClick={handleApproveRoster}
                                        className="px-4 py-2 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg text-xs font-medium shadow-md shadow-emerald-200 hover:shadow-lg transition-all flex items-center gap-1.5 active:scale-95"
                                    >
                                        <svg className="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2.5" d="M5 13l4 4L19 7" /></svg>
                                        Approve Roster
                                    </button>
                                )}

                                {canApprove && weekApprovalStatus.has_pending && (
                                    <button
                                        onClick={handleRejectRoster}
                                        className="px-3.5 py-2 bg-rose-50 hover:bg-rose-100 text-rose-700 border border-rose-200 rounded-lg text-xs font-medium transition-all flex items-center gap-1.5 active:scale-95"
                                    >
                                        <svg className="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M6 18L18 6M6 6l12 12" /></svg>
                                        Reject
                                    </button>
                                )}

                                {weekApprovalStatus.all_approved && (
                                    <button
                                        onClick={handleSendEmails}
                                        className="px-4 py-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-lg text-xs font-medium shadow-md shadow-indigo-200 hover:shadow-lg transition-all flex items-center gap-1.5 active:scale-95"
                                    >
                                        <svg className="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M3 8l7.89 4.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z" /></svg>
                                        Broadcast Alerts
                                    </button>
                                )}

                                {canApprove && (weekApprovalStatus.all_approved || weekApprovalStatus.has_rejected) && (
                                    <button
                                        onClick={handleResetToPending}
                                        className="px-3 py-2 text-gray-500 hover:text-gray-700 hover:bg-gray-100 rounded-lg text-xs font-medium transition-colors"
                                        title="Reset back to pending if revisions are needed"
                                    >
                                        Reset
                                    </button>
                                )}
                            </div>
                        </div>
                    )}

                    {/* 3. Modern Glassmorphism Control Bar */}
                    <div className="relative z-50 flex flex-col sm:flex-row items-stretch sm:items-center justify-between gap-3 bg-white/95 backdrop-blur-2xl p-3 sm:p-4 rounded-xl shadow-lg shadow-gray-200/50 border border-white/60">
                        <div className="flex items-center justify-between sm:justify-start gap-3 sm:gap-5 flex-wrap">
                            <div className="flex items-center bg-gray-100/80 p-1 rounded-lg border border-gray-100 ring-1 ring-black/5">
                                <button onClick={() => viewMode === 'week' ? handleWeekChange(-1) : handleMonthChange(-1)} className="p-1.5 sm:p-2 hover:bg-white rounded-lg transition-all text-gray-500 hover:text-indigo-600 shadow-sm hover:shadow-md">
                                    <svg className="w-3.5 h-3.5 sm:w-4 sm:h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="3" d="M15 19l-7-7 7-7" /></svg>
                                </button>
                                <span className="px-3 sm:px-5 text-[10px] sm:text-[11px] font-normal text-gray-700 uppercase tracking-normal tabular-nums">{getViewModeLabel()}</span>
                                <button onClick={() => viewMode === 'week' ? handleWeekChange(1) : handleMonthChange(1)} className="p-1.5 sm:p-2 hover:bg-white rounded-lg transition-all text-gray-500 hover:text-indigo-600 shadow-sm hover:shadow-md">
                                    <svg className="w-3.5 h-3.5 sm:w-4 sm:h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="3" d="M9 5l7 7-7 7" /></svg>
                                </button>
                            </div>

                            {!isEmployee && (
                                <div className="h-8 w-px bg-gray-200"></div>
                            )}

                            {!isEmployee && (
                                <div className="relative z-50 group" ref={toolkitRef}>
                                    <button
                                        type="button"
                                        onClick={() => setShowAdvancedActions(!showAdvancedActions)}
                                        className="px-5 py-2.5 bg-gray-50 text-gray-600 rounded-lg font-normal text-[10px] uppercase tracking-normal hover:bg-white border border-gray-100 hover:border-gray-200 hover:shadow-sm transition-all flex items-center gap-2 group"
                                    >
                                        <svg className={`w-4 h-4 transition-transform duration-300 ${showAdvancedActions ? 'rotate-90' : ''}`} fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2.5" d="M12 6V4m0 2a2 2 0 100 4m0-4a2 2 0 110 4m-6 8a2 2 0 100-4m0 4a2 2 0 110-4m10 4a2 2 0 100-4m0 4a2 2 0 110-4m-4 1V12m0 8v-2m-2-5h4" /></svg>
                                        Toolkit
                                    </button>
                                    <div className={`absolute left-0 top-full mt-2 w-72 bg-white rounded-xl shadow-2xl border border-gray-200 p-2 z-[100] transition-all transform origin-top-left ring-1 ring-black/5 ${showAdvancedActions ? 'scale-100 opacity-100 pointer-events-auto' : 'scale-95 opacity-0 pointer-events-none'}`}>
                                        <div className="px-3 py-2 mb-1 flex items-center justify-between">
                                            <p className="text-[10px] font-normal text-indigo-500 uppercase tracking-normal leading-none">Management Power-ups</p>
                                            {weekApprovalStatus && (
                                                <span className={`text-[9px] px-1.5 py-0.5 rounded font-semibold uppercase ${
                                                    weekApprovalStatus.all_approved ? 'bg-emerald-100 text-emerald-700' : 'bg-amber-100 text-amber-700'
                                                }`}>
                                                    {weekApprovalStatus.all_approved ? 'Approved' : 'Pending'}
                                                </span>
                                            )}
                                        </div>

                                        {canApprove && weekApprovalStatus?.has_pending && (
                                            <button
                                                onClick={() => {
                                                    setShowAdvancedActions(false);
                                                    handleApproveRoster();
                                                }}
                                                disabled={!selectedCompany && !multiCompanyMode}
                                                className="w-full text-left px-3 py-2.5 text-[11px] font-normal uppercase rounded-lg flex items-center gap-3 transition-all text-emerald-700 hover:bg-emerald-600 hover:text-white group/item"
                                            >
                                                <div className="p-1.5 bg-emerald-50 group-hover/item:bg-white/20 rounded-md transition-colors">
                                                    <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2.5" d="M5 13l4 4L19 7" /></svg>
                                                </div>
                                                Approve Roster
                                            </button>
                                        )}

                                        {canApprove && weekApprovalStatus?.has_pending && (
                                            <button
                                                onClick={() => {
                                                    setShowAdvancedActions(false);
                                                    handleRejectRoster();
                                                }}
                                                disabled={!selectedCompany && !multiCompanyMode}
                                                className="w-full text-left px-3 py-2.5 text-[11px] font-normal uppercase rounded-lg flex items-center gap-3 transition-all text-rose-700 hover:bg-rose-600 hover:text-white group/item"
                                            >
                                                <div className="p-1.5 bg-rose-50 group-hover/item:bg-white/20 rounded-md transition-colors">
                                                    <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M6 18L18 6M6 6l12 12" /></svg>
                                                </div>
                                                Reject Roster
                                            </button>
                                        )}

                                        {canApprove && weekApprovalStatus && (weekApprovalStatus.all_approved || weekApprovalStatus.has_rejected) && (
                                            <button
                                                onClick={() => {
                                                    setShowAdvancedActions(false);
                                                    handleResetToPending();
                                                }}
                                                disabled={!selectedCompany && !multiCompanyMode}
                                                className="w-full text-left px-3 py-2.5 text-[11px] font-normal uppercase rounded-lg flex items-center gap-3 transition-all text-orange-700 hover:bg-orange-600 hover:text-white group/item"
                                            >
                                                <div className="p-1.5 bg-orange-50 group-hover/item:bg-white/20 rounded-md transition-colors">
                                                    <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15" /></svg>
                                                </div>
                                                Reset to Pending
                                            </button>
                                        )}

                                        <button
                                            onClick={() => {
                                                setShowAdvancedActions(false);
                                                handleDuplicateWeek();
                                            }}
                                            disabled={!selectedCompany && !multiCompanyMode}
                                            className={`w-full text-left px-3 py-2.5 text-[11px] font-normal uppercase rounded-lg flex items-center gap-3 transition-all group/item ${!selectedCompany ? 'opacity-50 cursor-not-allowed text-gray-400' : 'text-gray-600 hover:bg-primary hover:text-white'}`}
                                        >
                                            <div className="p-1.5 bg-indigo-50 group-hover/item:bg-white/20 rounded-md transition-colors">
                                                <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M8 7v8a2 2 0 002 2h6M8 7V5a2 2 0 012-2h4.586a1 1 0 01.707.293l4.414 4.414a1 1 0 01.293.707V15a2 2 0 01-2 2h-2M8 7H6a2 2 0 00-2 2v10a2 2 0 002 2h8a2 2 0 002-2v-2" /></svg>
                                            </div>
                                            Clone Schedule
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() => {
                                                setShowAdvancedActions(false);
                                                handleExport();
                                            }}
                                            disabled={!selectedCompany && companies.length !== 1 && !multiCompanyMode}
                                            className={`w-full text-left px-3 py-2.5 text-[11px] font-normal uppercase rounded-lg flex items-center gap-3 transition-all group/item ${!selectedCompany && companies.length !== 1 ? 'opacity-50 cursor-not-allowed text-gray-400' : 'text-gray-600 hover:bg-emerald-600 hover:text-white'}`}
                                        >
                                            <div className="p-1.5 bg-emerald-50 group-hover/item:bg-white/20 rounded-md transition-colors">
                                                <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l4.414 4.414a1 1 0 01.293.707V19a2 2 0 01-2 2z" /></svg>
                                            </div>
                                            Export Roster
                                        </button>
                                        <button
                                            onClick={() => {
                                                setShowAdvancedActions(false);
                                                handleSendEmails();
                                            }}
                                            disabled={!selectedCompany && !multiCompanyMode}
                                            className={`w-full text-left px-3 py-2.5 text-[11px] font-normal uppercase rounded-lg flex items-center gap-3 transition-all group/item ${!selectedCompany ? 'opacity-50 cursor-not-allowed text-gray-400' : 'text-gray-600 hover:bg-primary hover:text-white'}`}
                                        >
                                            <div className="p-1.5 bg-blue-50 group-hover/item:bg-white/20 rounded-md transition-colors">
                                                <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M3 8l7.89 4.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z" /></svg>
                                            </div>
                                            <span>Broadcast Alerts</span>
                                            {weekApprovalStatus && !weekApprovalStatus.all_approved && (
                                                <span className="ml-auto text-[8px] bg-amber-100 text-amber-700 px-1 py-0.5 rounded">Needs Approval</span>
                                            )}
                                        </button>
                                        <Link
                                            href={route('shift-rosters.management')}
                                            className="w-full text-left px-3 py-2.5 text-[11px] font-normal text-indigo-700 hover:bg-indigo-50 rounded-lg flex items-center gap-3 transition-all group/item"
                                        >
                                            <div className="p-1.5 bg-indigo-50 group-hover/item:bg-white/20 rounded-md transition-colors">
                                                <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4" /></svg>
                                            </div>
                                            All Schedules & Approvals
                                        </Link>
                                        {canBulkWeeklyOff && (
                                            <Link
                                                href={bulkWeeklyOffHref}
                                                onClick={() => setShowAdvancedActions(false)}
                                                className="w-full text-left px-3 py-2.5 text-[11px] font-normal text-indigo-700 hover:bg-indigo-600 hover:text-white rounded-lg flex items-center gap-3 transition-all group/item"
                                            >
                                                <div className="p-1.5 bg-indigo-50 group-hover/item:bg-white/20 rounded-md transition-colors">
                                                    <FiCalendar className="w-4 h-4" />
                                                </div>
                                                Bulk Weekly Off
                                            </Link>
                                        )}
                                        <button
                                            onClick={() => {
                                                setShowAdvancedActions(false);
                                                setShowTemplateModal(true);
                                            }}
                                            className="w-full text-left px-3 py-2.5 text-[11px] font-normal text-gray-600 uppercase hover:bg-purple-600 hover:text-white rounded-lg flex items-center gap-3 transition-all group/item"
                                        >
                                            <div className="p-1.5 bg-purple-50 group-hover/item:bg-white/20 rounded-md transition-colors">
                                                <FiInfo className="w-4 h-4" />
                                            </div>
                                            WhatsApp Template Format
                                        </button>
                                    </div>
                                </div>
                            )}
                        </div>

                        <div className="flex items-center gap-3">
                            {isEmployee && (
                                <div className="hidden lg:flex items-center gap-4 mr-4 animate-in fade-in duration-700">
                                    <div className="flex flex-col items-end">
                                        <span className="text-[9px] font-normal text-gray-400 uppercase tracking-normal leading-none">Logged In As</span>
                                        <span className="text-xs font-normal text-indigo-600 mt-0.5">{currentUser.name}</span>
                                    </div>
                                    <div className="h-8 w-px bg-gray-100"></div>
                                </div>
                            )}
                            <div className="flex bg-gray-100/50 p-1.5 rounded-lg border border-gray-100 ring-1 ring-black/5">
                                {['week', 'month'].map(mode => (
                                    <button
                                        key={mode}
                                        onClick={() => setViewMode(mode)}
                                        className={`px-5 py-2 text-[10px] font-normal rounded-lg transition-all uppercase tracking-normal ${viewMode === mode ? 'bg-white text-indigo-600 shadow-sm ring-1 ring-black/5' : 'text-gray-400 hover:text-gray-600 hover:bg-gray-200/50'}`}
                                    >
                                        {mode}
                                    </button>
                                ))}
                            </div>

                            {!isEmployee && canBulkWeeklyOff && (
                                <Link
                                    href={bulkWeeklyOffHref}
                                    className="px-4 py-2.5 bg-indigo-50 text-indigo-700 hover:bg-indigo-600 hover:text-white border border-indigo-200 rounded-lg font-normal text-[10px] uppercase tracking-normal transition-all shadow-sm flex items-center gap-1.5 active:scale-95"
                                    title="Redirect to Employee Directory in Bulk Weekly Off selection mode"
                                >
                                    <FiCalendar className="w-3.5 h-3.5" />
                                    Bulk Weekly Off
                                </Link>
                            )}

                            {!isEmployee && (
                                <Link
                                    href={route('shift-rosters.management')}
                                    className="px-4 py-2.5 bg-gray-50 text-gray-700 hover:bg-white border border-gray-200 hover:border-gray-300 rounded-lg font-normal text-[10px] uppercase tracking-normal transition-all shadow-sm flex items-center gap-1.5 active:scale-95"
                                    title="View All Rosters, Approvals & Schedules"
                                >
                                    <svg className="w-3.5 h-3.5 text-indigo-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z" /></svg>
                                    Approvals Overview
                                </Link>
                            )}

                            {!isEmployee && (
                                <button className="px-5 py-2.5 bg-primary text-white rounded-lg font-normal text-[10px] uppercase tracking-normal hover:brightness-110 shadow-lg shadow-primary/20 transition-all active:scale-95 flex items-center gap-2" onClick={() => router.get(route('shift-rosters.create'))}>
                                    <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="3" d="M12 4v16m8-8H4" /></svg>
                                    New Shift
                                </button>
                            )}
                        </div>
                    </div>

                    {/* 4. Main Roster Content Area */}
                    <div className="flex flex-col lg:flex-row gap-4 relative z-0">
                        {/* Management Sidebar */}
                        {!isEmployee && (
                            <div className="lg:w-[280px] flex flex-col gap-4 h-full shrink-0">
                                <div className="bg-white p-4 rounded-lg shadow-xl shadow-gray-200/40 border border-gray-100 flex flex-col gap-4 ring-1 ring-black/5">
                                    <div className="space-y-4">
                                        <div className="flex items-center gap-2 px-1">
                                            <div className="w-1.5 h-1.5 rounded-full bg-indigo-500"></div>
                                            <label className="text-[10px] font-normal text-gray-400 uppercase tracking-normal">Filter Schedule</label>
                                        </div>

                                        <div className="space-y-3">
                                            <div className="space-y-1">
                                                <p className="text-[9px] font-normal text-gray-500 uppercase ml-2 mb-1">Company Branch</p>
                                                <select
                                                    value={selectedCompany}
                                                    onChange={e => {
                                                        setSelectedCompany(e.target.value);
                                                        setSelectedDepartment('');
                                                    }}
                                                    className="w-full text-[11px] font-normal rounded-lg border-gray-100 bg-gray-50/80 focus:ring-2 focus:ring-indigo-500/20 focus:border-indigo-500 transition-all py-3.5"
                                                >
                                                    <option value="">All Branches</option>
                                                    {companies.map(c => <option key={c.id} value={c.id}>{c.name}</option>)}
                                                </select>
                                            </div>

                                            <div className="space-y-1">
                                                <p className="text-[9px] font-normal text-gray-500 uppercase ml-2 mb-1">Department</p>
                                                <select
                                                    value={selectedDepartment}
                                                    onChange={e => setSelectedDepartment(e.target.value)}
                                                    className="w-full text-[11px] font-normal rounded-lg border-gray-100 bg-gray-50/80 focus:ring-2 focus:ring-indigo-500/20 focus:border-indigo-500 transition-all py-3.5 disabled:opacity-50"
                                                    disabled={!selectedCompany && !multiCompanyMode}
                                                >
                                                    <option value="">All Departments</option>
                                                    {departments
                                                        .filter(d => !selectedCompany || !d.company_id || d.company_id == selectedCompany)
                                                        .map(d => <option key={d.id} value={d.id}>{d.name}</option>)}
                                                </select>
                                            </div>
                                        </div>
                                    </div>

                                    <div className="pt-2">
                                        <div className="relative group">
                                            <input
                                                type="text"
                                                placeholder="Search team..."
                                                value={searchTerm}
                                                onChange={e => setSearchTerm(e.target.value)}
                                                className="w-full pl-10 pr-3 py-2.5 text-[11px] font-normal rounded-lg border-gray-100 bg-gray-50/80 focus:ring-2 focus:ring-indigo-500/20 focus:border-indigo-500 transition-all"
                                            />
                                            <svg className="absolute left-4 top-1/2 -translate-y-1/2 h-4 w-4 text-gray-400 transition-colors group-focus-within:text-indigo-500" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2.5" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z" /></svg>
                                        </div>
                                    </div>

                                    <div className="bg-indigo-50/50 rounded-lg p-3 border border-indigo-100">
                                        <div className="flex items-center gap-3">
                                            <div className="p-2 bg-white rounded-lg shadow-sm">
                                                <svg className="w-4 h-4 text-indigo-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2.5" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z" /></svg>
                                            </div>
                                            <p className="text-[10px] font-normal text-indigo-900 uppercase tracking-normal">Insights</p>
                                        </div>
                                        <div className="mt-4 grid grid-cols-1 gap-3 sm:grid-cols-2">
                                            <div className="bg-white/80 p-3 rounded-lg shadow-[0_4px_10px_-2px_rgba(79,70,229,0.1)]">
                                                <p className="text-[8px] font-normal text-gray-400 uppercase tracking-normal">Active Shifts</p>
                                                <p className="text-base font-normal text-indigo-600 leading-tight mt-0.5">{rosters.length}</p>
                                            </div>
                                            <div className="bg-white/80 p-3 rounded-lg shadow-[0_4px_10px_-2px_rgba(79,70,229,0.1)]">
                                                <p className="text-[8px] font-normal text-gray-400 uppercase tracking-normal">Staff Count</p>
                                                <p className="text-base font-normal text-indigo-600 leading-tight mt-0.5">{filteredEmployees.length}</p>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        )}

                        {/* Premium Roster Grid/Table */}
                        <div className="flex-1 min-w-0 flex flex-col gap-4 relative">
                            {isLoading && (
                                <div className="absolute inset-0 bg-white/70 backdrop-blur-[2px] z-30 flex items-center justify-center rounded-xl transition-all">
                                    <div className="flex items-center gap-2.5 px-4 py-2 bg-white shadow-xl rounded-full border border-indigo-100 text-indigo-600 text-xs font-medium animate-pulse">
                                        <svg className="animate-spin h-4 w-4 text-indigo-600" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">
                                            <circle className="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" strokeWidth="4"></circle>
                                            <path className="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                                        </svg>
                                        <span>Updating schedule...</span>
                                    </div>
                                </div>
                            )}
                            <>
                                {/* Mobile Optimized View (Card List) */}
                                <div className="md:hidden flex flex-col gap-4 animate-in slide-in-from-bottom-2 duration-400">
                                    {filteredEmployees.length === 0 ? (
                                        <div className="bg-white rounded-lg border border-gray-100 p-8 text-center text-gray-500 font-normal">
                                            No employees found.
                                        </div>
                                    ) : (
                                        filteredEmployees.map(emp => {
                                            const rostersForEmp = days.map(day => rosterMap[`${emp.id}_${day.date}`]).filter(Boolean);
                                            // For employees, only show their own and others with shifts.
                                            // For managers, show everyone to allow assignment.
                                            if (isEmployee && rostersForEmp.length === 0 && emp.id !== currentUser.employee_id) return null;

                                            const isSelf = emp.id === currentUser.employee_id;
                                            return (
                                                <div key={emp.id} className={`p-5 rounded-lg border transition-all ${isSelf ? 'bg-indigo-600 text-white shadow-xl shadow-indigo-100 ring-4 ring-indigo-50 border-transparent' : 'bg-white border-gray-100 shadow-sm'}`}>
                                                    <div className="flex items-center gap-4 border-b border-black/5 pb-4 mb-4">
                                                        <Avatar src={emp.employee_image} name={emp.name} size="md" className={isSelf ? 'ring-4 ring-white/20 shadow-none' : ''} />
                                                        <div>
                                                            <h4 className="text-sm font-normal tracking-normal">{emp.name} {isSelf && '(You)'}</h4>
                                                            <p className={`text-[10px] font-normal uppercase tracking-normal ${isSelf ? 'text-indigo-100' : 'text-gray-400'}`}>{emp.designation || 'Specialist'}</p>
                                                        </div>
                                                    </div>
                                                    <div className="grid grid-cols-1 gap-2">
                                                        {days.map(day => {
                                                            const roster = rosterMap[`${emp.id}_${day.date}`];
                                                            const isLeave = Boolean(roster && (roster.shift_type === 'Leave' || roster.shift_time === 'On Leave' || (roster.notes && roster.notes.toLowerCase().includes('approved'))));
                                                            const hasExplicitWorkingRoster = Boolean(roster && roster.is_weekly_off === false && roster.shift_time && roster.shift_time !== 'Weekly Off');
                                                            const isWeeklyOff = !isLeave && !hasExplicitWorkingRoster && ((roster && (roster.is_weekly_off || roster.shift_time === 'Weekly Off')) || isEmployeeWeeklyOff(emp, day.date, day.day, appSettings));
                                                            const displayRoster = (!isWeeklyOff && roster && (roster.shift_time === 'Weekly Off' || roster.shift_type === 'Weekly Off')) ? null : roster;
                                                            if (!displayRoster && !isLeave && !isWeeklyOff) return null;
                                                            return (
                                                                <div key={day.date} className={`flex justify-between items-center p-3 rounded-lg ${isLeave ? 'border border-rose-200 bg-rose-50/70 text-rose-800' : isSelf ? 'bg-white/10' : 'bg-gray-50'} ${isWeeklyOff ? 'border border-amber-200 bg-amber-50/20' : ''}`}>
                                                                    <div className="flex flex-col">
                                                                        <span className={`text-[8px] font-normal uppercase tracking-normal ${isLeave ? 'text-rose-500' : isSelf ? 'text-indigo-100' : 'text-gray-400'}`}>{day.day}</span>
                                                                        <span className="text-xs font-normal">{day.label}</span>
                                                                    </div>
                                                                    <div className="text-right">
                                                                        {isLeave ? (
                                                                            <span className="text-xs font-semibold uppercase tracking-wide text-rose-700 flex items-center justify-end gap-1">
                                                                                <span className="w-1.5 h-1.5 rounded-full bg-rose-500 animate-pulse"></span>
                                                                                On Leave
                                                                            </span>
                                                                        ) : (
                                                                            <span className={`text-xs font-semibold uppercase tracking-wide ${isWeeklyOff ? 'text-amber-700' : (isSelf ? 'text-white' : 'text-indigo-600')}`}>
                                                                                {isWeeklyOff ? 'Weekly Off' : displayRoster.shift_time}
                                                                            </span>
                                                                        )}
                                                                        {isLeave ? (
                                                                            <p className="text-[9px] font-normal text-rose-500">{roster.notes || 'Approved Leave'}</p>
                                                                        ) : !isWeeklyOff && displayRoster?.shift_type && (
                                                                            <p className={`text-[9px] font-normal uppercase ${isSelf ? 'text-indigo-100' : 'text-gray-400'}`}>{displayRoster.shift_type}</p>
                                                                        )}
                                                                    </div>
                                                                </div>
                                                            );
                                                        })}
                                                    </div>
                                                </div>
                                            );
                                        })
                                    )}
                                </div>

                                {/* Premium Desktop Table View */}
                                <div className="hidden md:block bg-white shadow-2xl shadow-gray-200/50 border border-gray-100 rounded-lg overflow-hidden flex-1 relative group/table">
                                    <div className="overflow-auto custom-scrollbar h-[calc(100vh-200px)]">
                                        <table className="min-w-full border-separate border-spacing-0">
                                            <thead className="sticky top-0 z-40">
                                                <tr>
                                                    <th className="p-0 sticky left-0 z-[60] bg-white/95 backdrop-blur-md border-r border-b border-gray-100 min-w-[200px] shadow-[10px_0_30px_-15px_rgba(0,0,0,0.05)]">
                                                        <div className="px-5 py-3 text-left flex items-center gap-3">
                                                            <div className="w-8 h-8 rounded-lg bg-indigo-50 flex items-center justify-center">
                                                                 <svg className="w-4 h-4 text-indigo-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2.5" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z" /></svg>
                                                            </div>
                                                            <div className="flex flex-col">
                                                                <span className="text-[10px] font-normal text-gray-400 uppercase tracking-[0.2em] leading-none">Team Members</span>
                                                                <span className="text-[9px] font-normal text-indigo-400 mt-1 uppercase tracking-normal">{filteredEmployees.length} Total</span>
                                                            </div>
                                                        </div>
                                                    </th>
                                                    {days.map(day => {
                                                        const isToday = day.date === todayDate;
                                                        return (
                                                            <th key={day.date} className={`p-0 border-b border-gray-100 min-w-[160px] transition-all duration-300 ${isToday ? 'bg-indigo-50/20' : 'bg-white'}`}>
                                                                <div className="px-3 py-3 flex flex-col items-center relative group/day">
                                                                    {isToday && <div className="absolute top-0 inset-x-0 h-1 bg-indigo-600 rounded-full mx-6"></div>}
                                                                    <span className={`text-[10px] font-normal uppercase tracking-[0.15em] ${isToday ? 'text-indigo-600' : 'text-gray-400'}`}>{day.day}</span>
                                                                    <span className={`text-sm font-normal mt-1 ${isToday ? 'text-gray-900 scale-110 transition-transform' : 'text-gray-700'}`}>{day.label}</span>
                                                                    {isToday && <span className="mt-2 px-3 py-0.5 bg-primary text-[8px] font-normal text-white rounded-full uppercase tracking-normal animate-pulse shadow-lg shadow-indigo-100">Now Active</span>}
                                                                </div>
                                                            </th>
                                                        );
                                                    })}
                                                </tr>
                                            </thead>
                                            <tbody className="divide-y divide-gray-50/50">
                                                {filteredEmployees.length === 0 ? (
                                                    <tr>
                                                        <td colSpan={days.length + 1} className="px-6 py-12 text-center text-gray-400 font-normal">
                                                            No employees found.
                                                        </td>
                                                    </tr>
                                                ) : (
                                                    filteredEmployees.map(emp => {
                                                        const isSelf = emp.id === currentUser.employee_id;
                                                        return (
                                                            <tr key={emp.id} className={`group/row transition-all duration-300 ${isSelf ? 'hover:bg-indigo-50/30' : 'hover:bg-gray-50/50'}`}>
                                                                <td className={`p-0 sticky left-0 z-10 transition-all duration-500 border-r border-gray-50 shadow-[10px_0_30px_-15px_rgba(0,0,0,0.03)] ${isSelf ? 'bg-indigo-50/40 group-hover/row:bg-indigo-50/60' : 'bg-white group-hover/row:bg-gray-50'}`}>
                                                                    <div className="px-4 py-2 flex items-center gap-2">
                                                                        <div className="relative">
                                                                            <Avatar
                                                                                src={emp.employee_image}
                                                                                name={emp.name}
                                                                                size="sm"
                                                                                className={`ring-4 transition-all duration-500 ${isSelf ? 'ring-indigo-100 shadow-xl shadow-indigo-100' : 'ring-transparent'}`}
                                                                            />
                                                                            {isSelf && <div className="absolute -bottom-1 -right-1 w-4 h-4 bg-emerald-500 border-2 border-white rounded-full flex items-center justify-center" title="You are here"><div className="w-1 h-1 bg-white rounded-full animate-ping"></div></div>}
                                                                        </div>
                                                                        <div className="flex flex-col">
                                                                            <div className="flex items-center gap-2">
                                                                                <span className={`text-xs font-normal tracking-normal leading-none ${isSelf ? 'text-indigo-900' : 'text-gray-900'}`}>{emp.name}</span>
                                                                                {isSelf && <span className="text-[7px] font-normal bg-indigo-100 text-indigo-600 px-1.5 py-0.5 rounded uppercase tracking-[0.1em]">Self</span>}
                                                                            </div>
                                                                            <p className={`text-[10px] font-normal uppercase tracking-normal mt-1.5 leading-none transition-colors ${isSelf ? 'text-indigo-400' : 'text-gray-400 group-hover/row:text-gray-500'}`}>{emp.designation || 'Specialist'}</p>
                                                                        </div>
                                                                    </div>
                                                                </td>
                                                                {days.map(day => {
                                                                    const roster = rosterMap[`${emp.id}_${day.date}`];
                                                                    const isToday = day.date === todayDate;
                                                                    const isLeave = Boolean(roster && (roster.shift_type === 'Leave' || roster.shift_time === 'On Leave' || (roster.notes && roster.notes.toLowerCase().includes('approved'))));
                                                                    const hasExplicitWorkingRoster = Boolean(roster && roster.is_weekly_off === false && roster.shift_time && roster.shift_time !== 'Weekly Off');
                                                                    const isWeeklyOff = !isLeave && !hasExplicitWorkingRoster && ((roster && (roster.is_weekly_off || roster.shift_time === 'Weekly Off')) || isEmployeeWeeklyOff(emp, day.date, day.day, appSettings));
                                                                    const displayRoster = (!isWeeklyOff && roster && (roster.shift_time === 'Weekly Off' || roster.shift_type === 'Weekly Off')) ? null : roster;

                                                                    return (
                                                                        <td key={day.date} className={`p-2 transition-all duration-500 ${isLeave ? 'bg-rose-50/25' : isToday ? (isSelf ? 'bg-indigo-100/30' : 'bg-indigo-50/20') : ''}`}>
                                                                            {isLeave ? (
                                                                                <div className="p-2.5 rounded-lg border border-rose-200 bg-rose-50/80 shadow-sm flex flex-col justify-between min-h-[58px] transition-all duration-300 relative group/cell hover:shadow-md hover:border-rose-300">
                                                                                    <div className="flex items-center justify-between">
                                                                                        <span className="text-xs font-bold text-rose-800 tracking-tight flex items-center gap-1.5">
                                                                                            <span className="w-2 h-2 rounded-full bg-rose-500 inline-block animate-pulse"></span>
                                                                                            On Leave
                                                                                        </span>
                                                                                        <span className="text-[8px] font-bold uppercase tracking-wider px-1.5 py-0.5 rounded bg-rose-100 text-rose-700 border border-rose-200/60">
                                                                                            {roster.shift_type || 'Leave'}
                                                                                        </span>
                                                                                    </div>
                                                                                    <div className="text-[9px] font-medium text-rose-600 truncate mt-1" title={roster.notes || 'Approved Leave'}>
                                                                                        {roster.notes || 'Approved Leave'}
                                                                                    </div>
                                                                                    {!isEmployee && (
                                                                                        <button onClick={() => handleOpenEdit(roster, emp, day)} className="absolute -top-2 -right-2 opacity-0 group-hover/cell:opacity-100 p-1.5 bg-rose-600 text-white rounded-lg shadow-lg hover:scale-110 active:scale-95 transition-all z-30">
                                                                                            <svg className="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="3" d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z" /></svg>
                                                                                        </button>
                                                                                    )}
                                                                                </div>
                                                                            ) : isWeeklyOff ? (
                                                                                <div className="p-2 rounded-lg border border-amber-200 bg-amber-50/70 shadow-sm flex flex-col items-center justify-center h-12 text-center select-none animate-in fade-in duration-300">
                                                                                    <span className="text-[10px] font-bold text-amber-700 tracking-wider uppercase">Weekly Off</span>
                                                                                </div>
                                                                            ) : displayRoster ? (
                                                                                <div className={`p-2 rounded-lg border transition-all duration-500 flex flex-col gap-1 relative group/cell ${isSelf
                                                                                    ? 'bg-white border-indigo-200 shadow-lg shadow-indigo-100/50 ring-2 ring-indigo-50/30 scale-[1.02]'
                                                                                    : 'bg-white border-gray-100 shadow-sm hover:shadow-md hover:border-gray-200 group-hover/row:scale-[0.98] hover:scale-105 hover:!scale-110 hover:z-20'
                                                                                    }`}>
                                                                                    <div className="flex items-center justify-between">
                                                                                        <span className={`text-xs font-normal tracking-normal leading-none ${isSelf ? 'text-indigo-700' : 'text-gray-800'}`}>{displayRoster.shift_time}</span>
                                                                                        <div className="flex items-center gap-1">
                                                                                            {displayRoster.status === 'pending' && (
                                                                                                <span className="w-1.5 h-1.5 rounded-full bg-amber-400 animate-pulse" title="Pending Approval"></span>
                                                                                            )}
                                                                                            {displayRoster.status === 'rejected' && (
                                                                                                <span className="w-1.5 h-1.5 rounded-full bg-rose-500" title="Rejected"></span>
                                                                                            )}
                                                                                            <div className={`w-1.5 h-1.5 rounded-full ${displayRoster.shift_type === 'Evening' ? 'bg-amber-400' : (displayRoster.shift_type === 'Morning' ? 'bg-cyan-400' : 'bg-emerald-400')}`}></div>
                                                                                        </div>
                                                                                    </div>
                                                                                    <div className="flex items-center justify-between gap-1">
                                                                                        <span className="text-[8px] font-normal text-gray-400 uppercase tracking-normal truncate max-w-[90px]">{displayRoster.shift_type || 'General'}</span>
                                                                                        {displayRoster.status === 'pending' && (
                                                                                            <span className="text-[7px] font-semibold text-amber-700 bg-amber-50 px-1 py-0.5 rounded leading-none">pending</span>
                                                                                        )}
                                                                                        {displayRoster.status === 'rejected' && (
                                                                                            <span className="text-[7px] font-semibold text-rose-700 bg-rose-50 px-1 py-0.5 rounded leading-none">rejected</span>
                                                                                        )}
                                                                                    </div>

                                                                                    {!isEmployee && (
                                                                                        <button onClick={() => handleOpenEdit(displayRoster, emp, day)} className="absolute -top-2 -right-2 opacity-0 group-hover/cell:opacity-100 p-1.5 bg-primary text-white rounded-lg shadow-lg hover:scale-110 active:scale-95 transition-all z-30">
                                                                                            <svg className="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="3" d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z" /></svg>
                                                                                        </button>
                                                                                    )}

                                                                                    {displayRoster.notes && (
                                                                                        <div className="mt-1 pt-1.5 border-t border-gray-50 flex items-center gap-1.5 text-gray-400">
                                                                                            <svg className="w-3 h-3 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M7 8h10M7 12h4m1 8l-4-4H5a2 2 0 01-2-2V6a2 2 0 012-2h14a2 2 0 012 2v8a2 2 0 01-2 2h-3l-4 4z" /></svg>
                                                                                            <p className="text-[8px] font-normal line-clamp-1 italic">{displayRoster.notes}</p>
                                                                                        </div>
                                                                                    )}
                                                                                </div>
                                                                            ) : (
                                                                                <div
                                                                                    onClick={() => !isEmployee && handleOpenEdit(roster || null, emp, day)}
                                                                                    className={`h-12 border-2 border-dashed border-gray-100 rounded-lg flex flex-col items-center justify-center group/cell cursor-pointer hover:bg-white hover:border-indigo-100 hover:shadow-md hover:shadow-indigo-50/50 transition-all duration-500 ${isSelf ? 'border-indigo-50 bg-indigo-50/30' : ''}`}
                                                                                >
                                                                                    <div className="p-1.5 bg-gray-50 rounded-lg group-hover/cell:bg-indigo-50 group-hover/cell:scale-110 transition-all">
                                                                                        <span className={`text-[16px] leading-none transition-all font-thin ${isSelf ? 'text-indigo-200 group-hover/cell:text-indigo-400' : 'text-gray-200 group-hover/cell:text-indigo-300'}`}>+</span>
                                                                                    </div>
                                                                                </div>
                                                                            )}
                                                                        </td>
                                                                    );
                                                                })}
                                                            </tr>
                                                        );
                                                    })
                                                )}
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            </>
                        </div>
                    </div>
                </div>

                {/* Premium Edit Modal */}
                {
                    showEditModal && (
                        <div className="fixed inset-0 z-[200] flex items-center justify-center p-4 bg-gray-900/60 backdrop-blur-sm animate-in fade-in duration-200">
                            <div className="bg-white w-full max-w-md rounded-lg shadow-2xl overflow-hidden border border-white/20 transform animate-in slide-in-from-bottom-8 duration-300">
                                {/* Modal Header */}
                                <div className="bg-primary p-6 text-white flex justify-between items-center relative overflow-hidden">
                                    <div className="absolute top-0 right-0 w-32 h-32 bg-white/10 rounded-full -mr-16 -mt-16 blur-2xl"></div>
                                    <div className="relative z-10">
                                        <h3 className="text-lg font-normal uppercase tracking-normal">{editingRoster?.id ? 'Adjust Shift' : 'New Assignment'}</h3>
                                        <p className="text-[10px] font-normal text-indigo-100 uppercase mt-1">{editingRoster?.employee.name} • {editingRoster?.date}</p>
                                    </div>
                                    <button onClick={() => setShowEditModal(false)} className="bg-white/10 hover:bg-white/20 p-2 rounded-lg transition-all relative z-10">
                                        <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="3" d="M6 18L18 6M6 6l12 12" /></svg>
                                    </button>
                                </div>

                                {/* Modal Body */}
                                <div className="p-6 space-y-5">

                                    {/* Warning banner for already-approved shift */}
                                    {editingRoster?.id && editingRoster?.status === 'approved' && (
                                        <div className="flex items-start gap-3 p-3 bg-amber-50 border border-amber-200 rounded-xl text-amber-800 text-xs">
                                            <FaExclamationTriangle className="w-4 h-4 flex-shrink-0 mt-0.5 text-amber-600" />
                                            <div>
                                                <span className="font-bold">Caution:</span> This shift is already <strong>Approved</strong>. Saving changes will reset its status back to <strong>Pending Approval</strong> and require re-approval before broadcasting.
                                            </div>
                                        </div>
                                    )}

                                    {/* Templates */}
                                    <div className="space-y-2">
                                        <div className="flex items-center justify-between gap-2">
                                            <label className="text-[10px] font-normal text-gray-400 uppercase tracking-normal">Quick Templates</label>
                                            <div className="inline-flex rounded-lg border border-gray-200 bg-gray-50 p-0.5">
                                                <button
                                                    type="button"
                                                    onClick={() => setTemplateSource('branch')}
                                                    className={`px-2 py-0.5 text-[9px] font-semibold rounded transition-all ${
                                                        templateSource === 'branch'
                                                            ? 'bg-indigo-600 text-white shadow-xs'
                                                            : 'text-gray-500 hover:text-gray-800'
                                                    }`}
                                                >
                                                    Branch{branchHasCustomShifts ? ' ★' : ''}
                                                </button>
                                                <button
                                                    type="button"
                                                    onClick={() => setTemplateSource('global')}
                                                    className={`px-2 py-0.5 text-[9px] font-semibold rounded transition-all ${
                                                        templateSource === 'global'
                                                            ? 'bg-slate-800 text-white shadow-xs'
                                                            : 'text-gray-500 hover:text-gray-800'
                                                    }`}
                                                >
                                                    Global
                                                </button>
                                            </div>
                                        </div>
                                        <div className="flex flex-wrap gap-2">
                                            {Object.entries(activeShiftTemplates).filter(([k]) => k !== 'custom').map(([key, tpl]) => (
                                                <button
                                                    key={key}
                                                    type="button"
                                                    title={tpl?.time}
                                                    onClick={() => applyTemplate(key)}
                                                    className="px-3 py-1.5 bg-gray-50 hover:bg-indigo-50 text-[10px] font-normal text-gray-600 hover:text-indigo-600 rounded-lg border border-gray-100 hover:border-indigo-100 transition-all uppercase flex items-center gap-1"
                                                >
                                                    <span>{key.replace('_', ' ')}</span>
                                                    {tpl?.time && <span className="text-[9px] text-gray-400 lowercase">({tpl.time})</span>}
                                                </button>
                                            ))}
                                        </div>
                                    </div>

                                    <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                        <div className="space-y-1">
                                            <label className="text-[10px] font-normal text-gray-400 uppercase tracking-normal">Shift Timing</label>
                                            <div className="relative flex items-center">
                                                <input
                                                    type="text"
                                                    value={editForm.shift_time}
                                                    onChange={e => setEditForm({ ...editForm, shift_time: e.target.value })}
                                                    placeholder="e.g. 9:00 AM - 5:00 PM"
                                                    className="w-full bg-gray-50 border-gray-100 rounded-lg text-xs font-normal py-3 pr-10 focus:ring-indigo-500"
                                                />
                                                <button
                                                    type="button"
                                                    title="Select time with clock"
                                                    onClick={() => setShowClockPickerModal(true)}
                                                    className="absolute right-2 p-1.5 rounded-md text-gray-400 hover:text-indigo-600 hover:bg-indigo-50 transition-colors"
                                                >
                                                    <FiClock className="w-4 h-4" />
                                                </button>
                                            </div>
                                        </div>
                                        <div className="space-y-1">
                                            <label className="text-[10px] font-normal text-gray-400 uppercase tracking-normal">Category</label>
                                            <select
                                                value={editForm.shift_type}
                                                onChange={e => setEditForm({ ...editForm, shift_type: e.target.value })}
                                                className="w-full bg-gray-50 border-gray-100 rounded-lg text-xs font-normal py-3 focus:ring-indigo-500"
                                            >
                                                <option value="">General</option>
                                                {shiftTypes.map(t => <option key={t} value={t}>{t}</option>)}
                                            </select>
                                        </div>
                                    </div>

                                    <div className="space-y-1">
                                        <label className="text-[10px] font-normal text-gray-400 uppercase tracking-normal">Notes / Requests</label>
                                        <textarea
                                            value={editForm.notes}
                                            onChange={e => setEditForm({ ...editForm, notes: e.target.value })}
                                            rows="2"
                                            className="w-full bg-gray-50 border-gray-100 rounded-lg text-xs font-normal p-3 focus:ring-indigo-500"
                                            placeholder="Add any special instructions..."
                                        />
                                    </div>
                                </div>

                                {/* Modal Footer */}
                                <div className="p-6 bg-gray-50/50 border-t border-gray-100 flex items-center justify-between">
                                    {editingRoster?.id && (
                                        <button onClick={handleDeleteShift} disabled={isSaving} className="p-3 text-red-500 hover:bg-red-50 rounded-lg transition-all">
                                            <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16" /></svg>
                                        </button>
                                    )}
                                    <div className="flex gap-2 ml-auto">
                                        <button onClick={() => setShowEditModal(false)} className="px-6 py-3 text-[10px] font-normal text-gray-500 uppercase hover:text-gray-700">Cancel</button>
                                        <button onClick={handleSaveShift} disabled={isSaving} className="px-8 py-3 bg-primary text-white rounded-lg text-[10px] font-normal uppercase tracking-normal hover:brightness-110 shadow-lg shadow-primary/20 active:scale-95 shadow-lg shadow-indigo-100 transition-all flex items-center gap-2">
                                            {isSaving ? <div className="w-3 h-3 border-2 border-white/30 border-t-white rounded-full animate-spin"></div> : (editingRoster?.id ? 'Update' : 'Commit')}
                                        </button>
                                    </div>
                                </div>
                            </div>
                        </div>
                    )
                }

                {/* Duplicate / Clone Week Modal */}
                {
                    showDuplicateModal && (
                        <div className="fixed inset-0 z-[200] flex items-center justify-center p-4 bg-gray-950/70 backdrop-blur-sm animate-in fade-in duration-200">
                            <div className="bg-white w-full max-w-lg rounded-[3px] shadow-2xl overflow-hidden border border-gray-200 ring-1 ring-black/10 transform animate-in zoom-in-95 duration-200">
                                {/* Header with Theme Color */}
                                <div className="bg-primary px-6 py-4 text-white flex justify-between items-center rounded-t-[3px] relative overflow-hidden">
                                    <div className="flex items-center gap-3 relative z-10">
                                        <div className="p-2 bg-white/10 rounded-[2px] border border-white/20 text-white flex items-center justify-center">
                                            <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M8 7v8a2 2 0 002 2h6M8 7V5a2 2 0 012-2h4.586a1 1 0 01.707.293l4.414 4.414a1 1 0 01.293.707V15a2 2 0 01-2 2h-2M8 7H6a2 2 0 00-2 2v10a2 2 0 002 2h8a2 2 0 002-2v-2" />
                                            </svg>
                                        </div>
                                        <div>
                                            <h3 className="text-sm font-bold uppercase tracking-wider text-white">
                                                Clone Shift Roster
                                            </h3>
                                            <p className="text-[11px] text-white/80 mt-0.5 font-normal">
                                                Duplicate weekly schedule to target dates
                                            </p>
                                        </div>
                                    </div>
                                    <button
                                        onClick={() => setShowDuplicateModal(false)}
                                        className="p-1.5 text-white/80 hover:text-white hover:bg-white/15 rounded-[2px] transition-all relative z-10"
                                        title="Close"
                                    >
                                        <svg className="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2.5" d="M6 18L18 6M6 6l12 12" />
                                        </svg>
                                    </button>
                                </div>

                                {/* Modal Body */}
                                <div className="p-6 space-y-4 text-xs">
                                    {/* 1. What We Are Cloning: Source Details */}
                                    <div className="border border-gray-200 bg-gray-50/90 rounded-[3px] p-3.5 space-y-2">
                                        <div className="flex items-center justify-between text-[10px] font-semibold tracking-wider text-gray-500 uppercase">
                                            <span>Source Schedule To Clone</span>
                                            <span className="px-2 py-0.5 bg-white border border-gray-200 rounded-[2px] text-gray-700 font-medium">
                                                {selectedCompanyObj?.name || 'Selected Branch'}
                                                {selectedDepartment && ` • ${departments.find(d => d.id == selectedDepartment)?.name || 'Dept'}`}
                                            </span>
                                        </div>

                                        <div className="flex items-center gap-2 text-gray-900 font-bold text-sm">
                                            <svg className="w-4 h-4 text-primary shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                                <path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z" />
                                            </svg>
                                            <span>{sourceWeekDetails.label}</span>
                                        </div>

                                        <div className="flex items-center gap-2 pt-1 flex-wrap">
                                            <div className="inline-flex items-center gap-1.5 px-2.5 py-1 bg-primary/10 border border-primary/20 rounded-[2px] text-primary font-semibold text-[11px]">
                                                <svg className="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z" /></svg>
                                                <span>{sourceWeekDetails.shiftsCount} Shifts</span>
                                            </div>
                                            <div className="inline-flex items-center gap-1.5 px-2.5 py-1 bg-white border border-gray-200 rounded-[2px] text-gray-700 font-medium text-[11px]">
                                                <svg className="w-3.5 h-3.5 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z" /></svg>
                                                <span>{sourceWeekDetails.empCount} Employees</span>
                                            </div>
                                            <span className={`ml-auto px-2 py-0.5 rounded-[2px] text-[10px] font-bold uppercase tracking-wider ${
                                                weekApprovalStatus?.all_approved
                                                    ? 'bg-emerald-100 text-emerald-800 border border-emerald-200'
                                                    : 'bg-amber-100 text-amber-800 border border-amber-200'
                                            }`}>
                                                {weekApprovalStatus?.all_approved ? 'Approved Source' : 'Pending Source'}
                                            </span>
                                        </div>
                                    </div>

                                    {/* 2. Target Week Selection */}
                                    <div className="space-y-1.5">
                                        <label className="text-[11px] font-semibold text-gray-700 uppercase tracking-wider block">
                                            Target Week Date (Monday)
                                        </label>
                                        <input
                                            type="date"
                                            value={targetDuplicateDate}
                                            onChange={e => setTargetDuplicateDate(e.target.value)}
                                            className="w-full px-3.5 py-2.5 bg-white border border-gray-300 rounded-[3px] text-xs font-medium text-gray-900 focus:outline-none focus:ring-1 focus:ring-primary focus:border-primary transition-all shadow-sm"
                                        />
                                        <p className="text-[10px] text-gray-400">
                                            Select any day in the target week — it will automatically snap to Monday.
                                        </p>
                                    </div>

                                    {/* Target Week Live Preview */}
                                    {targetMondayPreview && (
                                        <div className={`p-3 rounded-[3px] border text-xs transition-all ${
                                            targetMondayPreview.isSameAsSource
                                                ? 'bg-rose-50 border-rose-200 text-rose-800'
                                                : 'bg-primary/5 border-primary/20 text-gray-900'
                                        }`}>
                                            {targetMondayPreview.isSameAsSource ? (
                                                <div className="flex items-center gap-2">
                                                    <FaExclamationTriangle className="w-4 h-4 text-rose-600 shrink-0" />
                                                    <span className="font-semibold">Target week is the same as the source week. Please choose a different target week.</span>
                                                </div>
                                            ) : (
                                                <div className="flex items-center justify-between">
                                                    <div className="space-y-0.5">
                                                        <span className="text-[10px] uppercase font-bold text-primary tracking-wider block">Target Period Preview</span>
                                                        <div className="font-bold text-gray-900 text-xs flex items-center gap-1.5">
                                                            <span>{targetMondayPreview.fullRangeLabel}</span>
                                                        </div>
                                                    </div>
                                                    <span className="px-2 py-1 bg-primary text-white text-[10px] font-bold rounded-[2px] uppercase tracking-wider">
                                                        Target Week
                                                    </span>
                                                </div>
                                            )}
                                        </div>
                                    )}

                                    {/* 3. Important Rules / Info Notice */}
                                    <div className="bg-amber-50/80 p-3 rounded-[3px] border border-amber-200/80 flex gap-2.5 items-start text-xs text-amber-900">
                                        <FaExclamationTriangle className="w-4 h-4 text-amber-600 shrink-0 mt-0.5" />
                                        <div className="space-y-1">
                                            <p className="font-semibold text-amber-900">Important Schedule Notes:</p>
                                            <ul className="text-[11px] text-amber-800 list-disc pl-4 space-y-0.5 leading-relaxed">
                                                <li>Existing shifts in the target week will be replaced.</li>
                                                <li>Cloned shifts will be initialized as <strong>Pending Approval</strong> so management can review them before broadcast.</li>
                                                <li>Weekly off days will be automatically re-applied according to target week dates and each employee's settings.</li>
                                            </ul>
                                        </div>
                                    </div>
                                </div>

                                {/* Modal Footer */}
                                <div className="px-6 py-3.5 bg-gray-50 border-t border-gray-200 rounded-b-[3px] flex items-center justify-end gap-2.5">
                                    <button
                                        type="button"
                                        onClick={() => setShowDuplicateModal(false)}
                                        className="px-4 py-2 text-xs font-semibold text-gray-700 bg-white hover:bg-gray-100 border border-gray-300 rounded-[3px] transition-all"
                                    >
                                        Cancel
                                    </button>
                                    <button
                                        type="button"
                                        onClick={() => confirmDuplicateWeek(false)}
                                        disabled={isSaving || !targetDuplicateDate || targetMondayPreview?.isSameAsSource}
                                        className="px-5 py-2 bg-primary hover:brightness-110 active:scale-[0.99] text-white text-xs font-semibold rounded-[3px] shadow-sm transition-all flex items-center gap-2 disabled:opacity-50 disabled:cursor-not-allowed"
                                    >
                                        {isSaving ? (
                                            <>
                                                <div className="w-3.5 h-3.5 border-2 border-white/30 border-t-white rounded-full animate-spin"></div>
                                                <span>Cloning Schedule...</span>
                                            </>
                                        ) : (
                                            <>
                                                <svg className="w-3.5 h-3.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M8 7v8a2 2 0 002 2h6M8 7V5a2 2 0 012-2h4.586a1 1 0 01.707.293l4.414 4.414a1 1 0 01.293.707V15a2 2 0 01-2 2h-2M8 7H6a2 2 0 00-2 2v10a2 2 0 002 2h8a2 2 0 002-2v-2" /></svg>
                                                <span>Clone Schedule</span>
                                            </>
                                        )}
                                    </button>
                                </div>
                            </div>
                        </div>
                    )
                }

                {/* Template Format Modal */}
                <Modal show={showTemplateModal} onClose={() => setShowTemplateModal(false)} maxWidth="2xl">
                    <div className="p-6">
                        <h2 className="text-lg font-normal text-gray-900 mb-4 flex items-center">
                            <FiInfo className="mr-2 text-indigo-500" /> Meta WhatsApp Template Format
                        </h2>
                        <p className="text-sm text-gray-600 mb-6">
                            To use Meta WhatsApp notifications, you must create a template in your Facebook Business Manager that exactly matches this format.
                        </p>

                        <div className="mb-6 bg-gray-50 p-4 rounded-lg border border-gray-200 shadow-sm">
                            <div className="flex items-center justify-between mb-3 border-b pb-2">
                                <h3 className="font-normal text-gray-800">Shift Roster Notification</h3>
                                <button
                                    onClick={() => copyToClipboard('Hi {{1}},\n\nHere is your shift roster for {{2}} at {{3}}:\n\n{{4}}\n\nPlease arrive 10 mins early. Contact HR for any queries.')}
                                    className="flex items-center text-xs px-2.5 py-1.5 bg-white border border-gray-300 rounded hover:bg-gray-50 text-indigo-600 transition-colors font-normal"
                                >
                                    {copiedRoster ? <><FiCheck className="mr-1.5" /> Copied!</> : <><FiCopy className="mr-1.5" /> Copy Body</>}
                                </button>
                            </div>
                            <div className="bg-white p-3 rounded border border-gray-200 text-sm font-mono text-gray-700 whitespace-pre-wrap leading-relaxed">
                                Hi {'{{1}}'},{'\n\n'}
                                Here is your shift roster for {'{{2}}'} at {'{{3}}'}:{'\n\n'}
                                {'{{4}}'}{'\n\n'}
                                Please arrive 10 mins early. Contact HR for any queries.
                            </div>
                            <ul className="text-xs text-gray-500 mt-3 list-disc pl-5 space-y-1">
                                <li><strong>{`{{1}}`}</strong>: Employee Name</li>
                                <li><strong>{`{{2}}`}</strong>: Date Range</li>
                                <li><strong>{`{{3}}`}</strong>: Company Name</li>
                                <li><strong>{`{{4}}`}</strong>: Roster Summary List</li>
                            </ul>
                        </div>

                        <div className="mt-6 flex justify-end">
                            <button
                                onClick={() => setShowTemplateModal(false)}
                                className="px-5 py-2.5 bg-gray-800 text-white rounded-lg hover:bg-gray-700 font-normal text-xs uppercase tracking-normal transition-colors"
                            >
                                Close
                            </button>
                        </div>
                    </div>
                </Modal>

                <style dangerouslySetInnerHTML={{
                    __html: `
                .custom-scrollbar::-webkit-scrollbar { width: 6px; height: 6px; }
                .custom-scrollbar::-webkit-scrollbar-track { background: transparent; }
                .custom-scrollbar::-webkit-scrollbar-thumb { background: #e2e8f0; border-radius: 10px; }
                .custom-scrollbar::-webkit-scrollbar-thumb:hover { background: #cbd5e1; }
                @keyframes fadeIn { from { opacity: 0; } to { opacity: 1; } }
                @keyframes slideInUp { from { transform: translateY(20px); opacity: 0; } to { transform: translateY(0); opacity: 1; } }
                .animate-in { animation: fadeIn 0.2s ease-out; }
                .slide-in-from-bottom-8 { animation: slideInUp 0.3s cubic-bezier(0.16, 1, 0.3, 1); }
            `}} />
                {/* Reject Roster Modal */}
                <Modal show={rejectionModal.show} onClose={() => setRejectionModal({ show: false, reason: '', processing: false })} maxWidth="md">
                    <div className="p-6">
                        <div className="flex items-center gap-3 mb-3">
                            <div className="w-9 h-9 rounded-full bg-rose-50 flex items-center justify-center text-rose-600">
                                <svg className="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path strokeLinecap="round" strokeLinejoin="round" strokeWidth="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" /></svg>
                            </div>
                            <h3 className="text-base font-semibold text-gray-900">Reject Shift Roster</h3>
                        </div>
                        <p className="text-xs text-gray-500 mb-4 leading-relaxed">
                            Please provide feedback or a reason for rejecting this schedule. The creator will be able to review your notes, update shifts, and resubmit for approval.
                        </p>
                        <div className="mb-4">
                            <label className="block text-[10px] font-bold text-gray-600 uppercase mb-1">Rejection Reason / Notes</label>
                            <textarea
                                value={rejectionModal.reason}
                                onChange={(e) => setRejectionModal(prev => ({ ...prev, reason: e.target.value }))}
                                placeholder="e.g. Please re-assign Friday evening shift to ensure adequate coverage..."
                                rows={3}
                                className="w-full text-xs rounded-lg border-gray-200 focus:ring-rose-500 focus:border-rose-500 p-2.5"
                            />
                        </div>
                        <div className="flex justify-end gap-2">
                            <button
                                type="button"
                                onClick={() => setRejectionModal({ show: false, reason: '', processing: false })}
                                className="px-4 py-2 text-xs font-medium text-gray-700 bg-gray-100 hover:bg-gray-200 rounded-lg transition-colors"
                            >
                                Cancel
                            </button>
                            <button
                                type="button"
                                disabled={rejectionModal.processing}
                                onClick={submitRejection}
                                className="px-4 py-2 text-xs font-medium text-white bg-rose-600 hover:bg-rose-700 rounded-lg shadow-sm disabled:opacity-50 transition-colors"
                            >
                                {rejectionModal.processing ? 'Rejecting...' : 'Confirm Rejection'}
                            </button>
                        </div>
                    </div>
                </Modal>

                <ConfirmationModal
                    show={confirmingAction.show}
                    title={confirmingAction.title}
                    message={confirmingAction.message}
                    onConfirm={confirmingAction.onConfirm}
                    onClose={() => setConfirmingAction(prev => ({ ...prev, show: false }))}
                    type={confirmingAction.type}
                    processing={confirmingAction.processing}
                    hideCancel={confirmingAction.hideCancel}
                    confirmText={confirmingAction.confirmText}
                />

                {/* Duplicate Week Conflict Confirmation Modal */}
                <Modal
                    show={duplicateConflictModal.show}
                    onClose={() => setDuplicateConflictModal(prev => ({ ...prev, show: false }))}
                    maxWidth="md"
                    zIndexClass="z-[900]"
                    roundedClass="rounded-[3px]"
                    className="border border-gray-200 shadow-2xl"
                >
                    <div className="p-6 flex flex-col gap-4 text-xs">
                        <div className="flex items-start gap-3">
                            <div className="p-2.5 bg-amber-50 text-amber-600 rounded-[2px] border border-amber-200 flex-shrink-0">
                                <FaExclamationTriangle className="w-5 h-5" />
                            </div>
                            <div>
                                <h3 className="text-sm font-bold text-gray-900 uppercase tracking-wider">Target Week Has Existing Shifts</h3>
                                <p className="text-xs text-gray-600 mt-1 leading-relaxed">
                                    The week starting <strong className="text-gray-900 font-bold">{duplicateConflictModal.targetWeek}</strong> already contains <strong className="text-gray-900 font-bold">{duplicateConflictModal.total} shift(s)</strong> ({duplicateConflictModal.approved} approved, {duplicateConflictModal.pending} pending).
                                </p>
                            </div>
                        </div>

                        {duplicateConflictModal.approved > 0 && (
                            <div className="p-3 bg-rose-50 border border-rose-200 rounded-[2px] text-rose-700 text-xs flex items-start gap-2">
                                <FaExclamationTriangle className="w-3.5 h-3.5 mt-0.5 flex-shrink-0 text-rose-600" />
                                <span><strong>Caution:</strong> {duplicateConflictModal.approved} already-approved shift(s) will be replaced and reset back to <strong>Pending Approval</strong>.</span>
                            </div>
                        )}

                        <div className="flex justify-end gap-2.5 pt-2 border-t border-gray-100">
                            <button
                                type="button"
                                onClick={() => setDuplicateConflictModal(prev => ({ ...prev, show: false }))}
                                className="px-4 py-2 text-xs font-semibold text-gray-700 bg-white hover:bg-gray-100 border border-gray-300 rounded-[3px] transition-all"
                            >
                                Cancel
                            </button>
                            <button
                                type="button"
                                disabled={isSaving}
                                onClick={() => confirmDuplicateWeek(true)}
                                className="px-5 py-2 text-xs font-semibold text-white bg-amber-600 hover:bg-amber-700 rounded-[3px] shadow-sm active:scale-[0.99] transition-all"
                            >
                                {isSaving ? 'Cloning...' : 'Confirm Override & Clone'}
                            </button>
                        </div>
                    </div>
                </Modal>

                <ShiftTimeClockPickerModal
                    show={showClockPickerModal}
                    onClose={() => setShowClockPickerModal(false)}
                    initialValue={editForm.shift_time}
                    initialType={editForm.shift_type}
                    title={`Select Shift Time${editingRoster?.employee?.name ? ` • ${editingRoster.employee.name}` : ''}`}
                    templates={activeShiftTemplates}
                    templateSourceLabel={templateSource === 'global' ? 'Global Timings' : (branchHasCustomShifts ? 'Branch Custom Timings' : 'Global Timings')}
                    onApply={({ shift_time, shift_type }) => {
                        setEditForm(prev => ({
                            ...prev,
                            shift_time,
                            shift_type: shift_type || prev.shift_type,
                        }));
                    }}
                />
            </>
        </AuthenticatedLayout>
    );
}