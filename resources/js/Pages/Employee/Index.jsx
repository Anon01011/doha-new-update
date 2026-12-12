import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { useState, useEffect, useMemo } from 'react';
import { hasPermission } from '@/helpers/permissions';
import { employeeRouteKey, employeeRoute } from '@/helpers/employee-routes';
import Avatar from '@/Components/Avatar';
import Modal from '@/Components/Modal';
import axios from 'axios';
import ConfirmationModal from '@/Components/ConfirmationModal';
import SearchableSelect from '@/Components/SearchableSelect';
import MultiCheckboxSelect from '@/Components/MultiCheckboxSelect';
import { FiSearch, FiUsers, FiCheckCircle, FiClock, FiGrid, FiUserPlus, FiSend, FiList, FiPlus, FiEye, FiEdit2, FiTrash2, FiAlertCircle, FiAlertTriangle, FiDownload, FiUpload, FiFileText, FiX, FiCalendar } from 'react-icons/fi';
import { formatDate } from '@/helpers/dateHelpers';
import { WEEK_DAYS, getEmployeeWeeklyOffInfo, normalizeDateOnly } from '@/helpers/weeklyOff';

export default function Index({ employees, status, filter: initialFilter = '', search: initialSearch = '', stats = {}, companies = [] }) {
    const page = usePage();
    const auth = page.props?.auth;
    const appSettings = page.props?.appSettings;
    const pageUrl = page.url;
    const user = auth?.user || {};
    const initialParams = typeof window !== 'undefined' ? new URLSearchParams(window.location.search) : new URLSearchParams();
    const canBulkTransfer = hasPermission(user, 'create-employees') || hasPermission(user, 'edit-employees');
    const canBulkWeeklyOff = hasPermission(user, 'manage-bulk-weekly-off');
    const canBulkActions = canBulkTransfer || canBulkWeeklyOff;
    const isBulkWeeklyOffParam = initialParams.get('bulk_mode') === 'weekly_off';
    const [searchTerm, setSearchTerm] = useState(initialSearch || '');
    const filter = initialFilter || initialParams.get('filter') || '';
    const [departmentId, setDepartmentId] = useState(initialParams.get('department_id') || '');
    const [companyIdFilter] = useState(initialParams.get('company_id') || '');
    const departments = page.props?.departments || [];
    const [targetCompanyId, setTargetCompanyId] = useState('');
    const [availableDepartments, setAvailableDepartments] = useState([]);
    const [targetDepartmentId, setTargetDepartmentId] = useState('');
    const [selectedEmployees, setSelectedEmployees] = useState([]);
    const [processingTransfer, setProcessingTransfer] = useState(false);
    const [isSelectionMode, setIsSelectionMode] = useState(Boolean(canBulkWeeklyOff && isBulkWeeklyOffParam));
    const [bulkModeType, setBulkModeType] = useState(canBulkWeeklyOff && isBulkWeeklyOffParam ? 'weekly_off' : '');
    const [showTransferModal, setShowTransferModal] = useState(false);

    // Bulk Weekly Off State
    const [showWeeklyOffModal, setShowWeeklyOffModal] = useState(false);
    const [weeklyOffDays, setWeeklyOffDays] = useState(['Friday']);
    const [weeklyOffEffectiveDate, setWeeklyOffEffectiveDate] = useState(new Date().toLocaleDateString('en-CA'));
    const [weeklyOffMode, setWeeklyOffMode] = useState('upsert_date');
    const [processingWeeklyOff, setProcessingWeeklyOff] = useState(false);
    const [weeklyOffErrors, setWeeklyOffErrors] = useState({});
    const [weeklyOffOverrideModal, setWeeklyOffOverrideModal] = useState({
        open: false,
        pendingMode: 'upsert_date',
        conflicts: [],
    });

    // Import State
    const [showImportModal, setShowImportModal] = useState(false);
    const [importFile, setImportFile] = useState(null);
    const [importCompanyId, setImportCompanyId] = useState('');
    const [isImporting, setIsImporting] = useState(false);
    const [importError, setImportError] = useState('');
    const [categoryFilter, setCategoryFilter] = useState(initialParams.get('category') || '');

    const [confirmingAction, setConfirmingAction] = useState({
        show: false,
        title: '',
        message: '',
        onConfirm: () => { },
        type: 'info',
        hideCancel: false
    });

    const closeModal = () => setConfirmingAction(prev => ({ ...prev, show: false }));

    const handleDeleteEmployee = (employee, e) => {
        if (e) e.stopPropagation();
        setConfirmingAction({
            show: true,
            title: `Delete ${employee.name}?`,
            message: `Are you sure you want to permanently delete employee "${employee.name}" (${employee.employee_code})? This will only succeed if the employee has no associated records (attendance, payroll, loans, leaves, etc.).`,
            type: 'danger',
            confirmText: 'Yes, Delete Employee',
            onConfirm: () => {
                router.delete(route('employees.destroy', employeeRouteKey(employee)), {
                    onFinish: () => closeModal(),
                });
            },
        });
    };

    // Activate bulk weekly off selection mode when redirected from Shift Roster (?bulk_mode=weekly_off)
    useEffect(() => {
        if (typeof window === 'undefined' || !canBulkWeeklyOff) return;
        const params = new URLSearchParams(window.location.search);
        if (params.get('bulk_mode') === 'weekly_off') {
            setIsSelectionMode(true);
            setBulkModeType('weekly_off');
        }
    }, [pageUrl, canBulkWeeklyOff]);

    const handleSearch = (e) => {
        if (e) e.preventDefault();
        router.get(route('employees.index'), {
            search: searchTerm,
            status,
            filter,
            department_id: departmentId,
            ...(companyIdFilter ? { company_id: companyIdFilter } : {}),
            ...(bulkModeType ? { bulk_mode: bulkModeType } : {}),
        }, { preserveState: true });
    };

    // Trigger search when department changes
    useEffect(() => {
        if (departmentId !== (new URLSearchParams(window.location.search).get('department_id') || '')) {
            handleSearch();
        }
    }, [departmentId]);

    // Bulk Actions
    const toggleSelectionMode = () => {
        const nextMode = !isSelectionMode;
        setIsSelectionMode(nextMode);
        setSelectedEmployees([]);
        if (!nextMode) {
            setBulkModeType('');
        }
    };

    const toggleEmployeeSelection = (employeeId) => {
        if (selectedEmployees.includes(employeeId)) {
            setSelectedEmployees(selectedEmployees.filter(id => id !== employeeId));
        } else {
            setSelectedEmployees([...selectedEmployees, employeeId]);
        }
    };

    const handleSelectAll = () => {
        if (selectedEmployees.length === employees.data.length) {
            setSelectedEmployees([]);
        } else {
            setSelectedEmployees(employees.data.map(emp => emp.id));
        }
    };

    const toggleSelection = (id) => {
        if (selectedEmployees.includes(id)) {
            setSelectedEmployees(selectedEmployees.filter(empId => empId !== id));
        } else {
            setSelectedEmployees([...selectedEmployees, id]);
        }
    };

    // Fetch departments when target company changes
    useEffect(() => {
        if (targetCompanyId) {
            axios.get(route('api.departments.byBranch'), { params: { branch_id: targetCompanyId } })
                .then(response => {
                    setAvailableDepartments(response.data.departments || []);
                    setTargetDepartmentId(''); // Reset department selection
                })
                .catch(error => {
                    console.error('Error fetching departments:', error);
                    setAvailableDepartments([]);
                });
        } else {
            setAvailableDepartments([]);
            setTargetDepartmentId('');
        }
    }, [targetCompanyId]);

    const handleBulkTransfer = () => {
        if (!targetCompanyId || !targetDepartmentId) return;

        // Filter out employees who are already in the target branch
        const effectiveEmployeeIds = selectedEmployees.filter(id => {
            const emp = employees.data.find(e => e.id === id);
            return emp && String(emp.company_id) !== String(targetCompanyId);
        });

        if (effectiveEmployeeIds.length === 0) {
            // If all selected employees are already in the target branch, show a message
            setConfirmingAction({
                show: true,
                title: 'Transfer Not Required',
                message: 'All selected employees are already in this branch.',
                type: 'warning',
                hideCancel: true,
                onConfirm: closeModal
            });
            return;
        }

        setProcessingTransfer(true);
        router.post(route('employees.bulk-transfer'), {
            employee_ids: effectiveEmployeeIds,
            company_id: targetCompanyId,
            department_id: targetDepartmentId
        }, {
            onSuccess: () => {
                setShowTransferModal(false);
                setIsSelectionMode(false);
                setSelectedEmployees([]);
                setProcessingTransfer(false);
                setTargetCompanyId('');
                setTargetDepartmentId('');
            },
            onError: () => {
                setProcessingTransfer(false);
            }
        });
    };

    const selectedConflictAnalysis = useMemo(() => {
        const list = employees.data || [];
        return selectedEmployees
            .map((id) => list.find((e) => e.id === id))
            .filter(Boolean)
            .map((emp) => {
                const rawRows = emp.weekly_offs || emp.weeklyOffs || [];
                const byDate = {};
                rawRows.forEach((row) => {
                    const effDate = normalizeDateOnly(row.effective_date) || 'Existing';
                    if (!byDate[effDate]) byDate[effDate] = [];
                    if (row.weekly_off_day && !byDate[effDate].includes(row.weekly_off_day)) {
                        byDate[effDate].push(row.weekly_off_day);
                    }
                });
                const dateGroups = Object.keys(byDate)
                    .sort()
                    .reverse()
                    .map((date) => ({
                        effective_date: date,
                        days: byDate[date],
                        isNewerThanChosen: Boolean(weeklyOffEffectiveDate && date !== 'Existing' && date > weeklyOffEffectiveDate),
                        isSameAsChosen: Boolean(weeklyOffEffectiveDate && date === weeklyOffEffectiveDate),
                    }));

                return {
                    id: emp.id,
                    name: emp.name,
                    employee_code: emp.employee_code,
                    hasStaffOverrides: rawRows.length > 0,
                    hasNewerThanChosen: dateGroups.some((g) => g.isNewerThanChosen),
                    dateGroups,
                };
            });
    }, [selectedEmployees, employees.data, weeklyOffEffectiveDate]);

    const openWeeklyOffModal = () => {
        setWeeklyOffErrors({});
        setWeeklyOffOverrideModal({ open: false, pendingMode: 'upsert_date', conflicts: [] });
        const todayStr = new Date().toLocaleDateString('en-CA');
        const firstEmp = employees.data?.find((e) => selectedEmployees.includes(e.id));
        const info = firstEmp ? getEmployeeWeeklyOffInfo(firstEmp, todayStr, appSettings) : { days: [] };
        if (info.days.length > 0) {
            setWeeklyOffDays(info.days);
        } else {
            setWeeklyOffDays(['Friday']);
        }
        setShowWeeklyOffModal(true);
    };

    const toggleWeeklyOffDay = (day) => {
        setWeeklyOffErrors((prev) => ({ ...prev, weekly_off_days: undefined }));
        setWeeklyOffDays((prev) =>
            prev.includes(day) ? prev.filter((d) => d !== day) : [...prev, day],
        );
    };

    const executeBulkWeeklyOff = (modeToUse) => {
        if (selectedEmployees.length === 0) return;
        if (modeToUse !== 'clear_to_default' && (weeklyOffDays.length === 0 || !weeklyOffEffectiveDate)) return;

        const payload = modeToUse === 'clear_to_default'
            ? {
                employee_ids: selectedEmployees,
                mode: 'clear_to_default',
            }
            : {
                employee_ids: selectedEmployees,
                weekly_off_days: weeklyOffDays,
                effective_date: weeklyOffEffectiveDate,
                mode: modeToUse,
            };

        setProcessingWeeklyOff(true);
        setWeeklyOffErrors({});
        router.post(route('employees.bulk-weekly-off'), payload, {
            preserveScroll: true,
            onSuccess: () => {
                setWeeklyOffOverrideModal({ open: false, pendingMode: 'upsert_date', conflicts: [] });
                setShowWeeklyOffModal(false);
                setIsSelectionMode(false);
                setBulkModeType('');
                setSelectedEmployees([]);
                setWeeklyOffErrors({});
            },
            onError: (errs) => {
                setWeeklyOffOverrideModal({ open: false, pendingMode: 'upsert_date', conflicts: [] });
                setWeeklyOffErrors(errs || {});
            },
            onFinish: () => {
                setProcessingWeeklyOff(false);
            },
        });
    };

    const handleBulkWeeklyOff = () => {
        if (selectedEmployees.length === 0) return;
        if (weeklyOffMode !== 'clear_to_default' && (weeklyOffDays.length === 0 || !weeklyOffEffectiveDate)) return;

        const conflicts = selectedConflictAnalysis.filter((item) => item.hasStaffOverrides);
        if (conflicts.length > 0 || weeklyOffMode === 'replace_all' || weeklyOffMode === 'clear_to_default') {
            setWeeklyOffOverrideModal({
                open: true,
                pendingMode: weeklyOffMode,
                conflicts,
            });
            return;
        }

        executeBulkWeeklyOff(weeklyOffMode);
    };

    // Calculate derived state for modal
    const getTransferSummary = () => {
        if (!targetCompanyId) return { valid: selectedEmployees.length, skipped: 0 };

        const valid = selectedEmployees.filter(id => {
            const emp = employees.data.find(e => e.id === id);
            return emp && String(emp.company_id) !== String(targetCompanyId);
        }).length;

        return { valid, skipped: selectedEmployees.length - valid };
    };

    const transferSummary = getTransferSummary();

    const handleExport = () => {
        const params = new URLSearchParams();
        if (searchTerm) params.append('search', searchTerm);
        if (status) params.append('status', status);
        if (filter) params.append('filter', filter);
        if (departmentId) params.append('department_id', departmentId);
        if (companyIdFilter) params.append('company_id', companyIdFilter);
        if (categoryFilter) params.append('category', categoryFilter);
        const queryStr = params.toString();
        window.location.href = route('employees.export') + (queryStr ? `?${queryStr}` : '');
    };

    const handleImport = (e) => {
        if (e) e.preventDefault();
        if (!importFile) {
            setImportError('Please select a CSV file to import.');
            return;
        }

        setIsImporting(true);
        setImportError('');

        const formData = new FormData();
        formData.append('file', importFile);
        if (importCompanyId) {
            formData.append('company_id', importCompanyId);
        }

        router.post(route('employees.import'), formData, {
            forceFormData: true,
            onSuccess: () => {
                setShowImportModal(false);
                setImportFile(null);
                setImportCompanyId('');
                setIsImporting(false);
            },
            onError: (err) => {
                setIsImporting(false);
                setImportError(err.file || err.error || 'Failed to import employees. Please verify file format.');
            }
        });
    };

    // Determine if we should filter the company dropdown
    // If all selected employees are from the same company, exclude that company from the list
    const selectedEmployeeObjects = employees.data.filter(e => selectedEmployees.includes(e.id));
    const uniqueCurrentCompanyIds = [...new Set(selectedEmployeeObjects.map(e => e.company_id))];
    const commonCompanyId = uniqueCurrentCompanyIds.length === 1 ? uniqueCurrentCompanyIds[0] : null;

    const availableCompanies = companies.filter(c => {
        if (commonCompanyId && String(c.id) === String(commonCompanyId)) {
            return false;
        }
        return true;
    });

    return (
        <AuthenticatedLayout>
            <Head title="Employees" />

            <div className="py-4 px-4 sm:px-6 lg:px-8 space-y-6">
                {/* Search and Filter Controls */}
                <div className="bg-white rounded-lg shadow-sm border border-slate-200 p-4">
                    <form onSubmit={handleSearch} className="flex flex-col md:flex-row gap-4 items-end">
                        <div className="flex-1 w-full">
                            <label className="block text-[10px] font-normal text-slate-500 uppercase tracking-normal mb-2 ml-1">Search Database</label>
                            <div className="relative">
                                <input
                                    type="text"
                                    value={searchTerm}
                                    onChange={(e) => setSearchTerm(e.target.value)}
                                    placeholder="Name, code, email, or designation..."
                                    className="w-full pl-10 pr-4 py-2 border border-slate-200 rounded-lg bg-slate-50/50 focus:ring-4 focus:ring-primary/10 focus:border-primary transition-all text-sm font-normal"
                                />
                                <FiSearch className="absolute left-3 top-2.5 h-4 w-4 text-slate-400" />
                            </div>
                        </div>

                        <div className="w-full md:w-64">
                            <label className="block text-[10px] font-normal text-slate-500 uppercase tracking-normal mb-2 ml-1">Department</label>
                            <SearchableSelect
                                value={departmentId}
                                options={[{ value: '', label: 'All Departments' }, ...departments.map(d => ({ value: String(d.id), label: d.name }))]}
                                onChange={(e) => setDepartmentId(e.target.value)}
                                placeholder="All Departments"
                                isClearable={true}
                            />
                        </div>

                        <div className="flex gap-2">
                            <button
                                type="submit"
                                className="bg-primary text-white px-6 py-2 rounded-lg hover:brightness-110 font-normal text-sm transition-all shadow-lg shadow-primary/20 active:scale-95"
                            >
                                Search
                            </button>
                            {(searchTerm || departmentId) && (
                                <Link
                                    href={route('employees.index', { status })}
                                    onClick={() => { setSearchTerm(''); setDepartmentId(''); }}
                                    className="bg-slate-100 text-slate-600 px-4 py-2 rounded-lg hover:bg-slate-200 font-normal text-sm transition-all"
                                >
                                    Clear
                                </Link>
                            )}
                        </div>
                    </form>
                </div>

                {/* Filter Controls */}
                <div className="flex flex-wrap gap-2">
                    <Link href={route('employees.index', { search: searchTerm, department_id: departmentId })} className={`px-4 py-1.5 rounded-full text-xs font-normal transition-all ${!status && filter !== 'new_hires' ? 'bg-primary text-white shadow-lg shadow-primary/20' : 'bg-white text-slate-500 border border-slate-200 hover:bg-slate-50'}`}>All Staff</Link>
                    <Link href={route('employees.index', { status: 'active', search: searchTerm, department_id: departmentId })} className={`px-4 py-1.5 rounded-full text-xs font-normal transition-all ${status === 'active' && filter !== 'new_hires' ? 'bg-emerald-600 text-white shadow-lg shadow-emerald-200' : 'bg-white text-slate-500 border border-slate-200 hover:bg-slate-50'}`}>Active</Link>
                    <Link href={route('employees.index', { status: 'waiting', search: searchTerm, department_id: departmentId })} className={`px-4 py-1.5 rounded-full text-xs font-normal transition-all ${status === 'waiting' && filter !== 'new_hires' ? 'bg-amber-500 text-white shadow-lg shadow-amber-200' : 'bg-white text-slate-500 border border-slate-200 hover:bg-slate-50'}`}>Pending Onboarding</Link>
                    <Link href={route('employees.index', { status: 'inactive', search: searchTerm, department_id: departmentId })} className={`px-4 py-1.5 rounded-full text-xs font-normal transition-all ${status === 'inactive' && filter !== 'new_hires' ? 'bg-rose-600 text-white shadow-lg shadow-rose-200' : 'bg-white text-slate-500 border border-slate-200 hover:bg-slate-50'}`}>Inactive</Link>
                    <Link href={route('employees.index', { filter: 'new_hires', search: searchTerm, department_id: departmentId })} className={`px-4 py-1.5 rounded-full text-xs font-normal transition-all ${filter === 'new_hires' || status === 'new_hires' ? 'bg-rose-600 text-white shadow-lg shadow-rose-200' : 'bg-white text-slate-500 border border-slate-200 hover:bg-slate-50'}`}>New Hires (Last 3 Months)</Link>
                </div>

                {/* Header Stats */}
                <div className="grid grid-cols-2 md:grid-cols-5 gap-4">
                    {[
                        { label: 'Total Staff', value: stats.total, colorCls: 'bg-primary', icon: <FiUsers className="w-5 h-5" />, filter: { status: '', filter: '' } },
                        { label: 'Active', value: stats.active, colorCls: 'bg-emerald-600', icon: <FiCheckCircle className="w-5 h-5" />, filter: { status: 'active', filter: '' } },
                        { label: 'Pending Onboarding', value: stats.pending_onboarding ?? stats.waiting ?? 0, colorCls: 'bg-amber-500', icon: <FiClock className="w-5 h-5" />, filter: { status: 'waiting', filter: '' } },
                        { label: 'Depts', value: stats.departments, colorCls: 'bg-indigo-600', icon: <FiGrid className="w-5 h-5" />, filter: null },
                        { label: 'New Hires (3 Mos)', value: stats.new_hires ?? stats.this_month ?? 0, colorCls: 'bg-rose-600', icon: <FiUserPlus className="w-5 h-5" />, filter: { filter: 'new_hires', status: '' } }
                    ].map((stat, i) => {
                        const isNewHireCard = stat.filter?.filter === 'new_hires';
                        const isNewHireActive = filter === 'new_hires' || status === 'new_hires';
                        const isSelected = stat.filter && (
                            (isNewHireCard && isNewHireActive) ||
                            (!isNewHireActive && stat.filter.status === 'active' && status === 'active') ||
                            (!isNewHireActive && stat.filter.status === 'waiting' && status === 'waiting') ||
                            (!isNewHireActive && stat.filter.status === '' && !status && !filter)
                        );

                        return (
                            <div key={i}
                                onClick={() => {
                                    if (!stat.filter) return;
                                    if (isNewHireCard && isNewHireActive) {
                                        // Toggle off to all staff
                                        router.get(route('employees.index'), { search: searchTerm, department_id: departmentId });
                                    } else {
                                        router.get(route('employees.index'), { ...stat.filter, search: searchTerm, department_id: departmentId });
                                    }
                                }}
                                className={`bg-white rounded-lg border p-4 shadow-sm group hover:shadow-md transition-all ${stat.filter ? 'cursor-pointer' : ''
                                    } ${isSelected
                                        ? isNewHireCard
                                            ? 'border-rose-500 ring-2 ring-rose-500/20'
                                            : 'border-primary ring-2 ring-primary/20'
                                        : 'border-slate-200'
                                    }`}>
                                <div className="flex items-center justify-between">
                                    <div>
                                        <p className="text-xs font-normal text-slate-500 mb-1">{stat.label}</p>
                                        <p className={`text-2xl font-normal transition-colors ${isSelected
                                                ? isNewHireCard ? 'text-rose-600 font-semibold' : 'text-primary font-semibold'
                                                : 'text-slate-900 group-hover:text-primary'
                                            }`}>
                                            {stat.value || 0}
                                        </p>
                                    </div>
                                    <div className={"p-2 " + stat.colorCls + " rounded-lg text-white shadow-md transition-all"}>
                                        {stat.icon}
                                    </div>
                                </div>
                                {stat.filter && (
                                    <p className="text-[9px] text-slate-400 mt-2">
                                        {isSelected ? (isNewHireCard ? '✓ Filter active (Click to clear)' : '✓ Filter active') : 'Click to filter'}
                                    </p>
                                )}
                            </div>
                        );
                    })}
                </div>

                {/* Category & Lifecycle Stats */}
                <div className="grid grid-cols-2 md:grid-cols-4 gap-3">
                    {[
                        { label: 'Permanent', value: stats.cat_permanent || 0, cat: 'Permanent', colorCls: 'bg-violet-600', badge: null },
                        { label: 'Contract', value: stats.cat_contract || 0, cat: 'Contract', colorCls: 'bg-blue-600', badge: (stats.contract_expiring_soon > 0) ? (stats.contract_expiring_soon + ' expiring') : null },
                        { label: 'On Probation', value: stats.on_probation || 0, cat: 'Probation', colorCls: 'bg-amber-500', badge: (stats.probation_ending_soon > 0) ? (stats.probation_ending_soon + ' ending soon') : null },
                        { label: 'Interns', value: stats.on_internship || 0, cat: 'Intern', colorCls: 'bg-cyan-600', badge: null },
                    ].map((s, i) => (
                        <div key={i}
                            onClick={() => { const next = categoryFilter === s.cat ? "" : s.cat; setCategoryFilter(next); router.get(route("employees.index"), { search: searchTerm, status, filter, category: next }, { preserveState: true, replace: true }); }}
                            className={"bg-white rounded-lg border p-3 shadow-sm cursor-pointer transition-all hover:shadow-md " + (categoryFilter === s.cat ? 'border-primary ring-2 ring-primary/20' : 'border-slate-200')}>
                            <div className="flex items-center justify-between mb-1">
                                <span className={"text-[10px] font-normal text-white px-2 py-0.5 rounded-full " + s.colorCls}>{s.label}</span>
                                {s.badge && <span className="text-[9px] font-normal text-amber-600 bg-amber-50 px-1.5 py-0.5 rounded-full border border-amber-200">{s.badge}</span>}
                            </div>
                            <p className={"text-xl font-normal " + (categoryFilter === s.cat ? 'text-primary' : 'text-slate-800')}>{s.value}</p>
                            <p className="text-[9px] text-slate-400 mt-0.5">Click to filter</p>
                        </div>
                    ))}
                </div>

                {/* Bulk Weekly Off Redirect Mode Banner */}
                {isSelectionMode && bulkModeType === 'weekly_off' && canBulkWeeklyOff && (
                    <div className="bg-indigo-50 border border-indigo-200 rounded-xl p-4 flex flex-col sm:flex-row sm:items-center justify-between gap-3 shadow-sm">
                        <div className="flex items-start sm:items-center gap-3">
                            <div className="p-2 bg-indigo-600 text-white rounded-lg shrink-0">
                                <FiCalendar className="w-4 h-4" />
                            </div>
                            <div>
                                <h4 className="text-sm font-semibold text-indigo-950">Bulk Weekly Off Selection Mode</h4>
                                <p className="text-xs text-indigo-700">
                                    Select the employees below (click cards or checkboxes), then click <span className="font-semibold">Set Weekly Off</span> to assign one or more weekly off days.
                                </p>
                            </div>
                        </div>
                        <div className="flex items-center gap-2 shrink-0">
                            <button
                                type="button"
                                onClick={handleSelectAll}
                                className="px-3 py-1.5 bg-white border border-indigo-200 text-indigo-700 hover:bg-indigo-100 rounded-lg text-xs font-medium transition-colors"
                            >
                                {selectedEmployees.length === employees.data.length && employees.data.length > 0 ? 'Deselect All' : 'Select All'}
                            </button>
                            {selectedEmployees.length > 0 && (
                                <button
                                    type="button"
                                    onClick={openWeeklyOffModal}
                                    className="px-3.5 py-1.5 bg-indigo-600 hover:bg-indigo-700 text-white rounded-lg text-xs font-medium shadow-sm transition-colors flex items-center gap-1.5"
                                >
                                    <FiCalendar className="w-3.5 h-3.5" />
                                    Set Weekly Off ({selectedEmployees.length})
                                </button>
                            )}
                            <button
                                type="button"
                                onClick={toggleSelectionMode}
                                className="px-3 py-1.5 text-xs text-slate-600 hover:text-slate-900 hover:bg-white rounded-lg transition-colors"
                            >
                                Exit Mode
                            </button>
                        </div>
                    </div>
                )}

                {/* Actions Bar */}
                <div className="bg-white rounded-lg shadow-sm p-4 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                    <div className="flex flex-wrap items-center gap-3">
                        <h3 className="text-lg font-normal text-gray-800">Employee List</h3>
                        {(filter === 'new_hires' || status === 'new_hires') && (
                            <span className="inline-flex items-center gap-1 px-2.5 py-0.5 rounded-full text-xs font-medium bg-rose-50 text-rose-700 border border-rose-200">
                                New Hires (Last 3 Months)
                                <button
                                    type="button"
                                    onClick={() => router.get(route('employees.index'), { search: searchTerm, department_id: departmentId })}
                                    className="hover:text-rose-900 ml-1"
                                    title="Clear filter"
                                >
                                    <FiX className="w-3.5 h-3.5" />
                                </button>
                            </span>
                        )}
                        <span className="text-sm text-gray-500">Showing {employees.data?.length || 0} of {employees.total || 0} employees</span>
                    </div>

                    <div className="flex flex-wrap items-center gap-2 sm:gap-3">
                        {/* Bulk Action Toggle */}
                        {canBulkActions && (
                            <>
                                {isSelectionMode ? (
                                    <>
                                        <div className="flex items-center gap-2 mr-2">
                                            <span className="text-sm font-normal text-gray-700 bg-gray-100 px-3 py-1 rounded-full">
                                                {selectedEmployees.length} Selected
                                            </span>
                                            <button
                                                onClick={handleSelectAll}
                                                className="text-sm text-blue-600 hover:text-blue-800 font-normal"
                                            >
                                                {selectedEmployees.length === employees.data.length ? 'Deselect All' : 'Select All'}
                                            </button>
                                        </div>

                                        {selectedEmployees.length > 0 && (
                                            <div className="flex flex-wrap items-center gap-2">
                                                {canBulkWeeklyOff && (
                                                    <button
                                                        type="button"
                                                        onClick={openWeeklyOffModal}
                                                        className="bg-indigo-600 text-white px-4 py-2 rounded-lg hover:bg-indigo-700 shadow-lg shadow-indigo-600/20 active:scale-95 text-sm font-normal transition-colors flex items-center gap-2"
                                                    >
                                                        <FiCalendar className="w-4 h-4" />
                                                        Set Weekly Off
                                                    </button>
                                                )}
                                                {canBulkTransfer && (
                                                    <button
                                                        type="button"
                                                        onClick={() => setShowTransferModal(true)}
                                                        className="bg-primary text-white px-4 py-2 rounded-lg hover:brightness-110 shadow-lg shadow-primary/20 active:scale-95 text-sm font-normal transition-colors flex items-center gap-2"
                                                    >
                                                        <FiSend className="w-4 h-4" />
                                                        Transfer Selected
                                                    </button>
                                                )}
                                            </div>
                                        )}

                                        <button
                                            onClick={toggleSelectionMode}
                                            className="text-gray-600 hover:text-gray-800 px-3 py-2 text-sm font-normal"
                                        >
                                            Cancel
                                        </button>
                                    </>
                                ) : (
                                    <button
                                        onClick={toggleSelectionMode}
                                        className="bg-white border border-gray-300 text-gray-700 px-4 py-2 rounded-lg hover:bg-gray-50 text-sm font-normal transition-colors flex items-center gap-2"
                                    >
                                        <FiList className="w-4 h-4" />
                                        Bulk Actions
                                    </button>
                                )}
                            </>
                        )}

                        {/* Export Button */}
                        <button
                            type="button"
                            onClick={handleExport}
                            className="bg-white border border-slate-200 text-slate-700 px-3.5 py-2 rounded-lg hover:bg-slate-50 text-sm font-normal transition-all shadow-sm flex items-center gap-2"
                            title="Export filtered employee list as CSV"
                        >
                            <FiDownload className="w-4 h-4 text-slate-500" />
                            <span>Export</span>
                        </button>

                        {/* Import Button */}
                        {hasPermission(user, 'create-employees') && (
                            <button
                                type="button"
                                onClick={() => {
                                    setImportFile(null);
                                    setImportError('');
                                    setShowImportModal(true);
                                }}
                                className="bg-white border border-slate-200 text-slate-700 px-3.5 py-2 rounded-lg hover:bg-slate-50 text-sm font-normal transition-all shadow-sm flex items-center gap-2"
                                title="Import employees from CSV"
                            >
                                <FiUpload className="w-4 h-4 text-slate-500" />
                                <span>Import</span>
                            </button>
                        )}

                        {hasPermission(user, 'create-employees') && (
                            <Link
                                href={route('employees.create')}
                                className="bg-primary text-white px-4 py-2 rounded-lg hover:brightness-110 shadow-lg shadow-primary/20 active:scale-95 text-sm font-normal flex items-center gap-2 transition-all"
                            >
                                <FiPlus className="w-4 h-4" />
                                Add Employee
                            </Link>
                        )}
                    </div>
                </div>

                {/* Employee Cards Grid */}
                {employees.data && employees.data.length > 0 ? (
                    <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 gap-4">
                        {employees.data.map((employee) => (
                            <div
                                key={employee.id}
                                className={`bg-white rounded-lg shadow-sm hover:shadow-md transition-all border relative overflow-hidden group ${selectedEmployees.includes(employee.id) ? 'border-primary ring-1 ring-primary bg-primary/5' : 'border-slate-200'
                                    }`}
                                onClick={() => isSelectionMode && toggleEmployeeSelection(employee.id)}
                            >
                                {isSelectionMode && (
                                    <div className="absolute top-2 right-2 z-10">
                                        <input
                                            type="checkbox"
                                            checked={selectedEmployees.includes(employee.id)}
                                            onChange={() => toggleEmployeeSelection(employee.id)}
                                            className="w-4 h-4 text-primary rounded border-slate-300 focus:ring-primary cursor-pointer"
                                            onClick={(e) => e.stopPropagation()}
                                        />
                                    </div>
                                )}

                                <div className={`p-4 flex gap-4 ${isSelectionMode ? 'cursor-pointer' : ''}`}>
                                    <Avatar
                                        src={employee.employee_image}
                                        name={employee.name}
                                        size="md"
                                        className="ring-4 ring-slate-50 group-hover:ring-primary/10 transition-all shadow-inner"
                                    />
                                    <div className="flex-1 min-w-0">
                                        {/* Header */}
                                        <div className="flex items-start justify-between mb-2">
                                            <div className="flex-1 min-w-0">
                                                <h4 className="font-semibold text-slate-900 text-sm truncate tracking-normal">{employee.name}</h4>
                                                <p className="text-[10px] text-slate-500 font-normal tracking-normal uppercase">{employee.employee_code}</p>
                                            </div>
                                            {!isSelectionMode && (
                                                <div className="flex space-x-1 shrink-0">
                                                    <Link
                                                        href={employeeRoute('employees.show', employee)}
                                                        className="text-slate-400 hover:text-primary p-1 transition-colors"
                                                        title="View Details"
                                                    >
                                                        <FiEye className="w-4 h-4" />
                                                    </Link>
                                                    {hasPermission(user, 'edit-employees') && (
                                                        <Link
                                                            href={employeeRoute('employees.edit', employee)}
                                                            className="text-slate-400 hover:text-emerald-600 p-1.5 transition-colors"
                                                            title="Edit"
                                                        >
                                                            <FiEdit2 className="w-4 h-4" />
                                                        </Link>
                                                    )}
                                                    {(user.role === 'admin' || hasPermission(user, 'delete-employees')) && (
                                                        <button
                                                            type="button"
                                                            onClick={(e) => handleDeleteEmployee(employee, e)}
                                                            className="text-slate-400 hover:text-rose-600 p-1.5 transition-colors"
                                                            title="Delete Employee"
                                                        >
                                                            <FiTrash2 className="w-4 h-4" />
                                                        </button>
                                                    )}
                                                </div>
                                            )}
                                        </div>

                                        {/* Details */}
                                        <div className="space-y-1.5">
                                            <div className="flex items-center justify-between text-xs">
                                                <span className="text-slate-500 font-normal">Position:</span>
                                                <span className="text-slate-900 font-semibold truncate max-w-[100px]">{employee.designation || 'N/A'}</span>
                                            </div>
                                            <div className="flex items-center justify-between text-xs">
                                                <span className="text-slate-500 font-normal">Branch:</span>
                                                <span className="text-slate-900 font-semibold truncate max-w-24">{employee.company?.name || 'N/A'}</span>
                                            </div>
                                            <div className="flex items-center justify-between text-xs">
                                                <span className="text-slate-500 font-normal">Department:</span>
                                                <span className="text-slate-900 font-semibold truncate max-w-24">{employee.department?.name || 'N/A'}</span>
                                            </div>
                                            {(() => {
                                                const todayStr = new Date().toLocaleDateString('en-CA');
                                                const info = getEmployeeWeeklyOffInfo(employee, todayStr, appSettings);
                                                const upcomingList = info.upcomingOverrides || [];
                                                if (info.days.length === 0 && upcomingList.length === 0) return null;
                                                const sourceShort = info.source === 'staff'
                                                    ? 'Staff'
                                                    : info.source === 'branch'
                                                        ? 'Branch'
                                                        : 'Setting';
                                                const sourceFull = info.source === 'staff'
                                                    ? 'Custom Staff Weekly Off'
                                                    : info.source === 'branch'
                                                        ? 'Branch Weekly Off'
                                                        : info.source === 'branch_setting'
                                                            ? 'Branch Attendance Settings'
                                                            : 'Global Attendance Settings';
                                                const daysLabel = info.days.length > 0
                                                    ? info.days.map(d => d.slice(0, 3)).join(', ')
                                                    : 'None active';
                                                const upcomingHint = upcomingList.length > 0
                                                    ? ` | Next (${upcomingList[0].effectiveDate}): ${upcomingList[0].days.map(d => d.slice(0, 3)).join(', ')}`
                                                    : '';
                                                return (
                                                    <div className="flex items-center justify-between text-xs gap-2">
                                                        <span className="text-slate-500 font-normal">Weekly Off:</span>
                                                        <span
                                                            className="text-indigo-700 font-semibold truncate max-w-[145px]"
                                                            title={`${info.days.join(', ') || 'None'} (${sourceFull})${upcomingHint}`}
                                                        >
                                                            {daysLabel} <span className="text-[10px] font-medium text-slate-400">({sourceShort})</span>
                                                        </span>
                                                    </div>
                                                );
                                            })()}
                                            <div className="mt-2 pt-2 border-t border-slate-50 flex items-center justify-between">
                                                <span className={`px-2 py-0.5 rounded-md text-[10px] font-normal uppercase tracking-normal ${employee.manual_status === 'waiting' ? 'bg-amber-50 text-amber-600' :
                                                    employee.is_active ? 'bg-emerald-50 text-emerald-600' :
                                                        'bg-rose-50 text-rose-600'
                                                    }`}>
                                                    {employee.manual_status === 'waiting' ? 'Pending Onboarding' : (employee.is_active ? 'Active' : 'Inactive')}
                                                </span>
                                                <span className="text-[10px] font-normal text-slate-400">{formatDate(employee.joined_date)}</span>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        ))}
                    </div>
                ) : (
                    <div className="bg-white rounded-lg shadow-sm p-12 text-center">
                        <div className="max-w-md mx-auto">
                            <FiAlertCircle className="w-16 h-16 text-gray-300 mx-auto mb-4" />
                            <h3 className="text-lg font-normal text-gray-900 mb-2">No employees found</h3>
                            <p className="text-gray-500 mb-6">Get started by adding your first employee to the system.</p>
                            <Link
                                href={route('employees.create')}
                                className="bg-primary text-white px-6 py-3 rounded-lg hover:brightness-110 shadow-lg shadow-primary/20 active:scale-95 font-normal inline-flex items-center gap-2"
                            >
                                <FiPlus className="w-5 h-5" />
                                Add Your First Employee
                            </Link>
                        </div>
                    </div>
                )}

                {/* Pagination Controls */}
                {employees.data && employees.data.length > 0 && (employees.last_page > 1) && (
                    <div className="bg-white rounded-lg shadow-sm p-4 flex items-center justify-between">
                        <div className="text-sm text-gray-700">
                            Showing <span className="font-normal">{employees.from}</span> to <span className="font-normal">{employees.to}</span> of{' '}
                            <span className="font-normal">{employees.total}</span> results
                        </div>
                        <div className="flex gap-2">
                            {employees.links.map((link, index) => {
                                if (link.url === null) {
                                    return (
                                        <span
                                            key={index}
                                            className="px-3 py-2 text-sm text-gray-400 bg-gray-100 rounded-md cursor-not-allowed"
                                            dangerouslySetInnerHTML={{ __html: link.label }}
                                        />
                                    );
                                }
                                return (
                                    <Link
                                        key={index}
                                        href={link.url}
                                        className={`px-3 py-2 text-sm rounded-md transition-colors ${link.active
                                            ? 'bg-blue-600 text-white font-normal'
                                            : 'bg-gray-100 text-gray-700 hover:bg-gray-200'
                                            }`}
                                        dangerouslySetInnerHTML={{ __html: link.label }}
                                        preserveScroll
                                    />
                                );
                            })}
                        </div>
                    </div>
                )}
            </div>

            {/* Transfer Modal */}
            <Modal show={showTransferModal} onClose={() => setShowTransferModal(false)}>
                <div className="p-6">
                    <h3 className="text-lg font-normal text-gray-900 mb-4">Transfer Employees</h3>

                    <div className="mb-4">
                        <p className="text-gray-600">
                            You have selected <span className="font-normal text-blue-600">{selectedEmployees.length}</span> employee(s).
                        </p>
                        {targetCompanyId && transferSummary.skipped > 0 && (
                            <div className="mt-2 p-3 bg-amber-50 border border-amber-200 rounded-md text-sm text-amber-800">
                                <span className="font-normal">{transferSummary.skipped}</span> employee(s) are already in the selected branch and will be <span className="font-normal underline">excluded</span> from this transfer.
                            </div>
                        )}
                        {targetCompanyId && (
                            <p className="mt-2 text-sm text-gray-500">
                                Effective Transfer: <span className="font-normal text-green-600">{transferSummary.valid}</span> employee(s).
                            </p>
                        )}
                    </div>

                    <div className="space-y-4">
                        <div>
                            <label className="block text-sm font-normal text-gray-700 mb-1">Target Branch (Company) *</label>
                            <SearchableSelect
                                value={targetCompanyId}
                                options={availableCompanies.map(c => ({ value: String(c.id), label: c.name }))}
                                onChange={(e) => setTargetCompanyId(e.target.value)}
                                placeholder="Select Target Branch"
                            />
                        </div>

                        <div>
                            <label className="block text-sm font-normal text-gray-700 mb-1">Target Department *</label>
                            <SearchableSelect
                                value={targetDepartmentId}
                                options={availableDepartments.map(d => ({ value: String(d.id), label: d.name }))}
                                onChange={(e) => setTargetDepartmentId(e.target.value)}
                                placeholder={!targetCompanyId ? 'Select Branch First' : 'Select Target Department'}
                                isDisabled={!targetCompanyId || transferSummary.valid === 0}
                            />
                            {!targetCompanyId && <p className="text-xs text-gray-500 mt-1">Please select a branch first.</p>}
                            {targetCompanyId && transferSummary.valid === 0 && <p className="text-xs text-red-500 mt-1">No eligible employees to transfer to this branch.</p>}
                        </div>
                    </div>

                    <div className="mt-6 flex justify-end gap-3">
                        <button
                            type="button"
                            onClick={() => setShowTransferModal(false)}
                            className="px-4 py-2 bg-gray-100 text-gray-700 rounded-md hover:bg-gray-200 font-normal"
                            disabled={processingTransfer}
                        >
                            Cancel
                        </button>
                        <button
                            type="button"
                            onClick={handleBulkTransfer}
                            disabled={!targetCompanyId || !targetDepartmentId || processingTransfer || transferSummary.valid === 0}
                            className="px-4 py-2 bg-primary text-white rounded-md hover:brightness-110 shadow-lg shadow-primary/20 active:scale-95 font-normal disabled:opacity-50 disabled:cursor-not-allowed flex items-center gap-2"
                        >
                            {processingTransfer ? (
                                <>
                                    <svg className="animate-spin h-4 w-4 text-white" fill="none" viewBox="0 0 24 24">
                                        <circle className="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" strokeWidth="4"></circle>
                                        <path className="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                                    </svg>
                                    Transferring...
                                </>
                            ) : (
                                'Confirm Transfer'
                            )}
                        </button>
                    </div>
                </div>
            </Modal>

            {/* Bulk Weekly Off Modal */}
            <Modal show={showWeeklyOffModal} onClose={() => !processingWeeklyOff && setShowWeeklyOffModal(false)}>
                <div className="p-6">
                    <div className="flex items-center gap-3 border-b border-slate-100 pb-4 mb-4">
                        <div className="p-2.5 bg-indigo-50 text-indigo-600 rounded-xl">
                            <FiCalendar className="w-5 h-5" />
                        </div>
                        <div>
                            <h3 className="text-lg font-medium text-slate-900">Set Bulk Weekly Off</h3>
                            <p className="text-xs text-slate-500">
                                Assign one or more weekly off days for <span className="font-semibold text-indigo-600">{selectedEmployees.length}</span> selected employee(s)
                            </p>
                        </div>
                    </div>

                    <div className="mb-4 flex flex-wrap gap-1.5">
                        {selectedEmployees.slice(0, 6).map((id) => {
                            const emp = employees.data?.find((e) => e.id === id);
                            if (!emp) return null;
                            return (
                                <span key={id} className="inline-flex items-center px-2.5 py-1 rounded-full text-xs font-medium bg-slate-100 text-slate-700">
                                    {emp.name}
                                </span>
                            );
                        })}
                        {selectedEmployees.length > 6 && (
                            <span className="inline-flex items-center px-2.5 py-1 rounded-full text-xs font-medium bg-indigo-50 text-indigo-700">
                                +{selectedEmployees.length - 6} more
                            </span>
                        )}
                    </div>

                    {Object.keys(weeklyOffErrors).length > 0 && (
                        <div className="mb-4 p-3 rounded-lg bg-rose-50 border border-rose-200 text-xs text-rose-700 space-y-1">
                            {Object.values(weeklyOffErrors).map((msg, idx) => (
                                <div key={idx}>{msg}</div>
                            ))}
                        </div>
                    )}

                    <div className="space-y-4">
                        {selectedConflictAnalysis.some((item) => item.hasStaffOverrides) && (
                            <div className="rounded-lg border border-amber-200 bg-amber-50/90 px-3.5 py-2.5 text-xs text-amber-900 flex items-start gap-2.5">
                                <FiAlertTriangle className="w-4 h-4 text-amber-600 shrink-0 mt-0.5" />
                                <div className="space-y-0.5">
                                    <div className="font-semibold">
                                        {selectedConflictAnalysis.filter((item) => item.hasStaffOverrides).length} of {selectedEmployees.length} selected employee(s) already have custom staff weekly off override(s).
                                    </div>
                                    {weeklyOffMode !== 'clear_to_default' && selectedConflictAnalysis.some((item) => item.hasNewerThanChosen) && (
                                        <p className="text-[11px] text-amber-800">
                                            Notice: One or more staff have a newer effective date after <span className="font-semibold">{weeklyOffEffectiveDate}</span>. Adding for this date alone will not replace newer dates unless you choose Replace All.
                                        </p>
                                    )}
                                </div>
                            </div>
                        )}

                        {weeklyOffMode !== 'clear_to_default' ? (
                            <>
                                <div>
                                    <div className="flex flex-wrap items-center justify-between gap-2 mb-2">
                                        <label className="block text-xs font-semibold text-slate-700 uppercase tracking-wide">
                                            Weekly Off Day(s) * <span className="text-indigo-600 normal-case font-medium">({weeklyOffDays.length} selected)</span>
                                        </label>
                                        <div className="flex flex-wrap items-center gap-1.5 text-[11px]">
                                            <button
                                                type="button"
                                                onClick={() => setWeeklyOffDays(['Friday', 'Saturday'])}
                                                className="px-2 py-0.5 rounded bg-slate-100 hover:bg-indigo-50 text-slate-600 hover:text-indigo-700 font-medium transition-colors"
                                            >
                                                Fri + Sat
                                            </button>
                                            <button
                                                type="button"
                                                onClick={() => setWeeklyOffDays(['Saturday', 'Sunday'])}
                                                className="px-2 py-0.5 rounded bg-slate-100 hover:bg-indigo-50 text-slate-600 hover:text-indigo-700 font-medium transition-colors"
                                            >
                                                Sat + Sun
                                            </button>
                                            <button
                                                type="button"
                                                onClick={() => setWeeklyOffDays(['Friday'])}
                                                className="px-2 py-0.5 rounded bg-slate-100 hover:bg-indigo-50 text-slate-600 hover:text-indigo-700 font-medium transition-colors"
                                            >
                                                Friday
                                            </button>
                                            <button
                                                type="button"
                                                onClick={() => setWeeklyOffDays(['Sunday'])}
                                                className="px-2 py-0.5 rounded bg-slate-100 hover:bg-indigo-50 text-slate-600 hover:text-indigo-700 font-medium transition-colors"
                                            >
                                                Sunday
                                            </button>
                                            {weeklyOffDays.length > 0 && (
                                                <button
                                                    type="button"
                                                    onClick={() => setWeeklyOffDays([])}
                                                    className="px-2 py-0.5 rounded bg-rose-50 hover:bg-rose-100 text-rose-600 font-medium transition-colors"
                                                >
                                                    Clear
                                                </button>
                                            )}
                                        </div>
                                    </div>
                                    <div className="grid grid-cols-4 sm:grid-cols-7 gap-1.5">
                                        {WEEK_DAYS.map((day) => {
                                            const active = weeklyOffDays.includes(day);
                                            return (
                                                <button
                                                    key={day}
                                                    type="button"
                                                    aria-pressed={active}
                                                    onClick={() => toggleWeeklyOffDay(day)}
                                                    className={`py-2 px-1 rounded-lg text-xs font-medium border transition-all ${active
                                                            ? 'bg-indigo-600 text-white border-indigo-600 shadow-sm'
                                                            : 'bg-slate-50 text-slate-700 border-slate-200 hover:bg-white hover:border-indigo-300'
                                                        }`}
                                                >
                                                    {day.slice(0, 3)}
                                                </button>
                                            );
                                        })}
                                    </div>
                                    {weeklyOffDays.length > 0 && (
                                        <p className="mt-1.5 text-[11px] text-indigo-700 font-medium">
                                            Selected: {WEEK_DAYS.filter((d) => weeklyOffDays.includes(d)).join(', ')}
                                        </p>
                                    )}
                                </div>

                                <div className="grid grid-cols-1 sm:grid-cols-2 gap-4">
                                    <div>
                                        <label className="block text-xs font-semibold text-slate-700 uppercase tracking-wide mb-1.5">
                                            Effective From *
                                        </label>
                                        <input
                                            type="date"
                                            value={weeklyOffEffectiveDate}
                                            onChange={(e) => setWeeklyOffEffectiveDate(e.target.value)}
                                            className="w-full rounded-lg border-slate-200 text-sm focus:border-indigo-500 focus:ring-indigo-500"
                                            required
                                        />
                                    </div>
                                    <div>
                                        <label className="block text-xs font-semibold text-slate-700 uppercase tracking-wide mb-1.5">
                                            Conflict / History Mode
                                        </label>
                                        <select
                                            value={weeklyOffMode}
                                            onChange={(e) => setWeeklyOffMode(e.target.value)}
                                            className="w-full rounded-lg border-slate-200 text-sm focus:border-indigo-500 focus:ring-indigo-500"
                                        >
                                            <option value="upsert_date">Add / Update for Effective Date</option>
                                            <option value="replace_all">Replace All Previous Overrides</option>
                                            <option value="clear_to_default">Clear Staff Overrides (Use Branch / Global Default)</option>
                                        </select>
                                    </div>
                                </div>
                            </>
                        ) : (
                            <div className="space-y-4">
                                <div>
                                    <label className="block text-xs font-semibold text-slate-700 uppercase tracking-wide mb-1.5">
                                        Conflict / History Mode
                                    </label>
                                    <select
                                        value={weeklyOffMode}
                                        onChange={(e) => setWeeklyOffMode(e.target.value)}
                                        className="w-full rounded-lg border-slate-200 text-sm focus:border-indigo-500 focus:ring-indigo-500"
                                    >
                                        <option value="upsert_date">Add / Update for Effective Date</option>
                                        <option value="replace_all">Replace All Previous Overrides</option>
                                        <option value="clear_to_default">Clear Staff Overrides (Use Branch / Global Default)</option>
                                    </select>
                                </div>
                                <div className="rounded-lg border border-rose-200 bg-rose-50/70 px-3.5 py-3 text-xs text-rose-900">
                                    <p className="font-semibold mb-1">Revert to Branch / Attendance Setting Default</p>
                                    <p className="text-[11px] text-rose-800">
                                        All custom staff-wise weekly off rows for the selected employee(s) will be deleted. Their weekly offs will automatically inherit their primary Branch Weekly Off configuration, or the Global / Branch Attendance Settings weekend days if none is set on the branch.
                                    </p>
                                </div>
                            </div>
                        )}

                        <p className="text-[11px] text-slate-500 bg-slate-50 border border-slate-200/70 rounded-lg px-3 py-2">
                            Priority order: Custom Staff Weekly Off &gt; Branch Weekly Off &gt; Branch Attendance Weekend Settings &gt; Global Attendance Weekend Settings.
                        </p>
                    </div>

                    <div className="mt-6 flex justify-end gap-3">
                        <button
                            type="button"
                            onClick={() => setShowWeeklyOffModal(false)}
                            className="px-4 py-2 bg-slate-100 text-slate-700 rounded-lg hover:bg-slate-200 text-sm font-medium"
                            disabled={processingWeeklyOff}
                        >
                            Cancel
                        </button>
                        <button
                            type="button"
                            onClick={handleBulkWeeklyOff}
                            disabled={
                                processingWeeklyOff
                                || selectedEmployees.length === 0
                                || (weeklyOffMode !== 'clear_to_default' && (weeklyOffDays.length === 0 || !weeklyOffEffectiveDate))
                            }
                            className={`px-4 py-2 text-white rounded-lg shadow-sm text-sm font-medium disabled:opacity-50 disabled:cursor-not-allowed flex items-center gap-2 ${
                                weeklyOffMode === 'clear_to_default'
                                    ? 'bg-rose-600 hover:bg-rose-700'
                                    : 'bg-indigo-600 hover:bg-indigo-700'
                            }`}
                        >
                            <FiCalendar className="w-4 h-4" />
                            <span>
                                {processingWeeklyOff
                                    ? 'Applying...'
                                    : weeklyOffMode === 'clear_to_default'
                                        ? 'Revert to Default'
                                        : 'Apply Weekly Off'}
                            </span>
                        </button>
                    </div>
                </div>
            </Modal>

            {/* Bulk Weekly Off Override Confirmation Modal */}
            <Modal
                show={weeklyOffOverrideModal.open}
                onClose={() => !processingWeeklyOff && setWeeklyOffOverrideModal((prev) => ({ ...prev, open: false }))}
            >
                <div className="p-6">
                    <div className="flex items-start gap-3 border-b border-slate-100 pb-4 mb-4">
                        <div className={`p-2.5 rounded-xl shrink-0 ${
                            weeklyOffOverrideModal.pendingMode === 'clear_to_default'
                                ? 'bg-rose-50 text-rose-600'
                                : 'bg-amber-50 text-amber-600'
                        }`}>
                            <FiAlertTriangle className="w-5 h-5" />
                        </div>
                        <div>
                            <h3 className="text-lg font-medium text-slate-900">
                                {weeklyOffOverrideModal.pendingMode === 'clear_to_default'
                                    ? 'Confirm Revert to Branch / Global Default'
                                    : 'Confirm Weekly Off Override'}
                            </h3>
                            <p className="text-xs text-slate-500 mt-0.5">
                                {weeklyOffOverrideModal.pendingMode === 'clear_to_default'
                                    ? `You are about to remove custom staff weekly off schedules for ${selectedEmployees.length} employee(s).`
                                    : `${weeklyOffOverrideModal.conflicts.length} of ${selectedEmployees.length} selected employee(s) already have custom weekly off override(s).`}
                            </p>
                        </div>
                    </div>

                    {weeklyOffOverrideModal.conflicts.length > 0 && (
                        <div className="mb-4 max-h-56 overflow-y-auto rounded-xl border border-slate-200 divide-y divide-slate-100 bg-slate-50/50">
                            {weeklyOffOverrideModal.conflicts.map((item) => (
                                <div key={item.id} className="px-3.5 py-2.5 text-xs flex flex-col gap-1">
                                    <div className="flex items-center justify-between gap-2">
                                        <span className="font-semibold text-slate-800">
                                            {item.name} {item.employee_code ? `(${item.employee_code})` : ''}
                                        </span>
                                        {item.hasNewerThanChosen && weeklyOffOverrideModal.pendingMode === 'upsert_date' && (
                                            <span className="px-2 py-0.5 rounded-full bg-amber-100 text-amber-800 text-[10px] font-semibold">
                                                Has newer date &gt; {weeklyOffEffectiveDate}
                                            </span>
                                        )}
                                    </div>
                                    <div className="flex flex-wrap gap-1.5">
                                        {item.dateGroups.map((group) => (
                                            <span
                                                key={group.effective_date}
                                                className={`inline-flex items-center gap-1 px-2 py-0.5 rounded text-[11px] border ${
                                                    group.isNewerThanChosen
                                                        ? 'bg-amber-50 border-amber-200 text-amber-800'
                                                        : group.isSameAsChosen
                                                            ? 'bg-indigo-50 border-indigo-200 text-indigo-800'
                                                            : 'bg-white border-slate-200 text-slate-600'
                                                }`}
                                            >
                                                <span className="font-medium">{group.effective_date}:</span>
                                                <span>{group.days.map((d) => d.slice(0, 3)).join(', ')}</span>
                                            </span>
                                        ))}
                                    </div>
                                </div>
                            ))}
                        </div>
                    )}

                    <div className="rounded-lg bg-amber-50/70 border border-amber-200 px-3.5 py-2.5 text-xs text-amber-900 mb-5 space-y-1">
                        {weeklyOffOverrideModal.pendingMode === 'clear_to_default' ? (
                            <p>
                                Proceeding will delete all custom staff weekly off schedules for the selected employee(s) so they use their Branch or Attendance Settings default.
                            </p>
                        ) : weeklyOffOverrideModal.pendingMode === 'replace_all' ? (
                            <p>
                                <span className="font-semibold">Replace All Previous Overrides</span> will delete every prior custom weekly off entry for all {selectedEmployees.length} employee(s) and set{' '}
                                <span className="font-semibold">{WEEK_DAYS.filter((d) => weeklyOffDays.includes(d)).join(', ')}</span> effective <span className="font-semibold">{weeklyOffEffectiveDate}</span>.
                            </p>
                        ) : (
                            <>
                                <p>
                                    <span className="font-semibold">Update Chosen Date Only</span> replaces any existing entries on <span className="font-semibold">{weeklyOffEffectiveDate}</span> and keeps earlier/later history intact.
                                </p>
                                {weeklyOffOverrideModal.conflicts.some((c) => c.hasNewerThanChosen) && (
                                    <p className="text-amber-800 font-medium">
                                        Warning: Because some selected staff have entries after {weeklyOffEffectiveDate}, today&apos;s active weekly off will still use their newest date unless you click &quot;Override &amp; Replace All&quot;.
                                    </p>
                                )}
                            </>
                        )}
                    </div>

                    <div className="flex flex-wrap justify-end gap-2.5">
                        <button
                            type="button"
                            onClick={() => setWeeklyOffOverrideModal((prev) => ({ ...prev, open: false }))}
                            disabled={processingWeeklyOff}
                            className="px-4 py-2 bg-slate-100 text-slate-700 rounded-lg hover:bg-slate-200 text-sm font-medium"
                        >
                            Cancel
                        </button>
                        {weeklyOffOverrideModal.pendingMode === 'upsert_date' && (
                            <button
                                type="button"
                                onClick={() => executeBulkWeeklyOff('upsert_date')}
                                disabled={processingWeeklyOff}
                                className="px-4 py-2 bg-indigo-50 text-indigo-700 border border-indigo-200 hover:bg-indigo-100 rounded-lg text-sm font-medium disabled:opacity-50"
                            >
                                {processingWeeklyOff ? 'Updating...' : 'Update Chosen Date Only'}
                            </button>
                        )}
                        {weeklyOffOverrideModal.pendingMode === 'clear_to_default' ? (
                            <button
                                type="button"
                                onClick={() => executeBulkWeeklyOff('clear_to_default')}
                                disabled={processingWeeklyOff}
                                className="px-4 py-2 bg-rose-600 hover:bg-rose-700 text-white rounded-lg shadow-sm text-sm font-medium disabled:opacity-50"
                            >
                                {processingWeeklyOff ? 'Reverting...' : 'Confirm Revert to Default'}
                            </button>
                        ) : (
                            <button
                                type="button"
                                onClick={() => executeBulkWeeklyOff('replace_all')}
                                disabled={processingWeeklyOff}
                                className="px-4 py-2 bg-amber-600 hover:bg-amber-700 text-white rounded-lg shadow-sm text-sm font-medium disabled:opacity-50"
                            >
                                {processingWeeklyOff
                                    ? 'Replacing...'
                                    : weeklyOffOverrideModal.pendingMode === 'upsert_date'
                                        ? 'Override & Replace All'
                                        : 'Confirm Replace All'}
                            </button>
                        )}
                    </div>
                </div>
            </Modal>

            {/* Employee CSV Import Modal */}
            <Modal show={showImportModal} onClose={() => !isImporting && setShowImportModal(false)}>
                <div className="p-6">
                    <div className="flex items-center justify-between border-b border-slate-100 pb-4 mb-4">
                        <div className="flex items-center gap-3">
                            <div className="p-2.5 bg-primary/10 text-primary rounded-xl">
                                <FiUpload className="w-5 h-5" />
                            </div>
                            <div>
                                <h3 className="text-lg font-medium text-slate-900">Import Employees (CSV)</h3>
                                <p className="text-xs text-slate-500">Upload a CSV file to create or bulk update employees</p>
                            </div>
                        </div>
                        <a
                            href={route('employees.download-template')}
                            className="inline-flex items-center gap-1.5 px-3 py-1.5 text-xs font-medium text-primary bg-primary/5 hover:bg-primary/10 rounded-lg transition-colors border border-primary/20"
                            download
                        >
                            <FiDownload className="w-3.5 h-3.5" />
                            Download Sample Template
                        </a>
                    </div>

                    {importError && (
                        <div className="mb-4 p-3 bg-rose-50 border border-rose-200 text-rose-700 text-xs rounded-lg flex items-start gap-2">
                            <FiAlertCircle className="w-4 h-4 flex-shrink-0 mt-0.5 text-rose-500" />
                            <span>{importError}</span>
                        </div>
                    )}

                    <form onSubmit={handleImport} className="space-y-4">
                        {companies.length > 1 && (
                            <div>
                                <label className="block text-xs font-medium text-slate-700 mb-1.5">Default Branch / Company (Optional)</label>
                                <SearchableSelect
                                    value={importCompanyId}
                                    options={companies.map(c => ({ value: String(c.id), label: c.name }))}
                                    onChange={e => setImportCompanyId(e.target.value)}
                                    placeholder="Use branch specified in CSV (or default)"
                                    isDisabled={isImporting}
                                    isClearable={true}
                                />
                                <p className="text-[11px] text-slate-400 mt-1">If the CSV row leaves branch empty, this selected branch will be used.</p>
                            </div>
                        )}

                        <div>
                            <label className="block text-xs font-medium text-slate-700 mb-1.5">Spreadsheet File (Excel or CSV) *</label>
                            <div className="relative border-2 border-dashed border-slate-200 hover:border-primary/50 transition-colors rounded-xl p-6 text-center bg-slate-50/50 group">
                                <input
                                    type="file"
                                    accept=".xlsx,.xls,.csv,text/csv,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,application/vnd.ms-excel"
                                    onChange={e => {
                                        if (e.target.files && e.target.files[0]) {
                                            setImportFile(e.target.files[0]);
                                            setImportError('');
                                        }
                                    }}
                                    className="absolute inset-0 w-full h-full opacity-0 cursor-pointer"
                                    disabled={isImporting}
                                />
                                {importFile ? (
                                    <div className="flex flex-col items-center">
                                        <div className="w-10 h-10 rounded-full bg-emerald-50 text-emerald-600 flex items-center justify-center mb-2">
                                            <FiFileText className="w-5 h-5" />
                                        </div>
                                        <p className="text-sm font-medium text-slate-800">{importFile.name}</p>
                                        <p className="text-xs text-slate-400 mt-0.5">{(importFile.size / 1024).toFixed(1)} KB — Click or drag to replace</p>
                                    </div>
                                ) : (
                                    <div className="flex flex-col items-center">
                                        <div className="w-10 h-10 rounded-full bg-primary/10 text-primary flex items-center justify-center mb-2 group-hover:scale-110 transition-transform">
                                            <FiUpload className="w-5 h-5" />
                                        </div>
                                        <p className="text-sm font-medium text-slate-700">Click to choose or drag & drop Excel / CSV file</p>
                                        <p className="text-xs text-slate-400 mt-0.5">Supports .xlsx, .xls, .csv files up to 15MB</p>
                                    </div>
                                )}
                            </div>
                        </div>

                        <div className="bg-slate-50 border border-slate-200/80 rounded-lg p-3 text-xs text-slate-600 space-y-1">
                            <p className="font-medium text-slate-700">Tips for seamless import:</p>
                            <ul className="list-disc list-inside space-y-0.5 text-slate-500 pl-1">
                                <li>Ensure column headers match the template (e.g. <b>Full Name</b>, <b>Employee Code</b>, <b>Branch</b>, <b>Designation</b>).</li>
                                <li>If <b>Employee Code</b> or <b>Email</b> matches an existing employee, their record will be automatically updated.</li>
                                <li>If left blank, employee codes will be auto-generated automatically.</li>
                            </ul>
                        </div>

                        <div className="flex items-center justify-end gap-3 pt-3 border-t border-slate-100">
                            <button
                                type="button"
                                onClick={() => setShowImportModal(false)}
                                className="px-4 py-2 text-sm font-normal text-slate-600 hover:bg-slate-100 rounded-lg transition-colors"
                                disabled={isImporting}
                            >
                                Cancel
                            </button>
                            <button
                                type="submit"
                                disabled={!importFile || isImporting}
                                className="px-5 py-2 text-sm font-medium bg-primary text-white rounded-lg hover:brightness-110 shadow-lg shadow-primary/20 active:scale-95 disabled:opacity-50 disabled:cursor-not-allowed flex items-center gap-2 transition-all"
                            >
                                {isImporting ? (
                                    <>
                                        <svg className="animate-spin h-4 w-4 text-white" fill="none" viewBox="0 0 24 24">
                                            <circle className="opacity-25" cx="12" cy="12" r="10" stroke="currentColor" strokeWidth="4"></circle>
                                            <path className="opacity-75" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4zm2 5.291A7.962 7.962 0 014 12H0c0 3.042 1.135 5.824 3 7.938l3-2.647z"></path>
                                        </svg>
                                        Importing...
                                    </>
                                ) : (
                                    <>
                                        <FiUpload className="w-4 h-4" />
                                        Upload & Import
                                    </>
                                )}
                            </button>
                        </div>
                    </form>
                </div>
            </Modal>

            <ConfirmationModal
                show={confirmingAction.show}
                title={confirmingAction.title}
                message={confirmingAction.message}
                onConfirm={confirmingAction.onConfirm}
                onClose={closeModal}
                type={confirmingAction.type}
                hideCancel={confirmingAction.hideCancel}
            />
        </AuthenticatedLayout >
    );
} 
