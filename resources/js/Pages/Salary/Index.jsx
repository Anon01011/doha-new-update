import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import React, { useState, useRef, useEffect } from 'react';
import { Head, Link, router, usePage } from '@inertiajs/react';
import {
    FaPlus, FaSearch, FaEye, FaEdit, FaTrash, FaMoneyBillWave,
    FaCheckCircle, FaTimesCircle, FaClock, FaChevronDown,
    FaFileInvoiceDollar, FaCalculator
} from 'react-icons/fa';
import Avatar from '@/Components/Avatar';
import ConfirmationModal from '@/Components/ConfirmationModal';
import { resolveCurrency } from '@/helpers/currency';

export default function Index({
    salaryPostings,
    month,
    year,
    companyId = '',
    departmentId = '',
    employeeId = '',
    companies = [],
    departments = [],
    employees = [],
    userRole = 'employee'
}) {
    const { auth, appSettings } = usePage().props;
    const user = auth?.user || {};
    const canManagePayroll = user.role === 'admin' || (user.permissions && user.permissions.includes('manage-payroll'));
    const canApprovePayroll = user.role === 'admin' || (user.permissions && (user.permissions.includes('approve-salary-postings') || user.permissions.includes('manage-payroll')));
    const { code: currency } = resolveCurrency({ appSettings });
    const [searchQuery, setSearchQuery] = useState('');

    const [modal, setModal] = useState({
        show: false,
        title: '',
        message: '',
        type: 'info',
        onConfirm: () => { },
        processing: false
    });

    const [bulkModal, setBulkModal] = useState(false);
    const [bulkData, setBulkData] = useState({
        month: month || new Date().getMonth() + 1,
        year: year || new Date().getFullYear(),
        company_ids: [],
        department_ids: [],
        employee_ids: []
    });
    const [companyDropOpen, setCompanyDropOpen] = useState(false);
    const [deptDropOpen, setDeptDropOpen] = useState(false);
    const [bulkEmpDropOpen, setBulkEmpDropOpen] = useState(false);
    const [companySearch, setCompanySearch] = useState('');
    const [deptSearch, setDeptSearch] = useState('');
    const [bulkEmpSearch, setBulkEmpSearch] = useState('');
    const companyDropRef = useRef(null);
    const deptDropRef = useRef(null);
    const bulkEmpDropRef = useRef(null);

    const [autoUpdateModal, setAutoUpdateModal] = useState(false);
    const [autoUpdateData, setAutoUpdateData] = useState({
        company_ids: [],
        department_ids: [],
        employee_ids: [],
        month: month || new Date().getMonth() + 1,
        year: year || new Date().getFullYear(),
    });
    const [autoCompanyDropOpen, setAutoCompanyDropOpen] = useState(false);
    const [autoCompanySearch, setAutoCompanySearch] = useState('');
    const autoCompanyDropRef = useRef(null);
    const [autoDeptDropOpen, setAutoDeptDropOpen] = useState(false);
    const [autoDeptSearch, setAutoDeptSearch] = useState('');
    const autoDeptDropRef = useRef(null);
    const [empDropOpen, setEmpDropOpen] = useState(false);
    const [empSearch, setEmpSearch] = useState('');
    const empDropRef = useRef(null);

    useEffect(() => {
        const handleClickOutside = (e) => {
            if (companyDropRef.current && !companyDropRef.current.contains(e.target)) {
                setCompanyDropOpen(false);
                setCompanySearch('');
            }
            if (deptDropRef.current && !deptDropRef.current.contains(e.target)) {
                setDeptDropOpen(false);
                setDeptSearch('');
            }
            if (bulkEmpDropRef.current && !bulkEmpDropRef.current.contains(e.target)) {
                setBulkEmpDropOpen(false);
                setBulkEmpSearch('');
            }
            if (autoCompanyDropRef.current && !autoCompanyDropRef.current.contains(e.target)) {
                setAutoCompanyDropOpen(false);
                setAutoCompanySearch('');
            }
            if (autoDeptDropRef.current && !autoDeptDropRef.current.contains(e.target)) {
                setAutoDeptDropOpen(false);
                setAutoDeptSearch('');
            }
            if (empDropRef.current && !empDropRef.current.contains(e.target)) {
                setEmpDropOpen(false);
                setEmpSearch('');
            }
        };
        document.addEventListener('mousedown', handleClickOutside);
        return () => document.removeEventListener('mousedown', handleClickOutside);
    }, []);

    const months = [
        { value: 1, label: 'January' }, { value: 2, label: 'February' }, { value: 3, label: 'March' },
        { value: 4, label: 'April' }, { value: 5, label: 'May' }, { value: 6, label: 'June' },
        { value: 7, label: 'July' }, { value: 8, label: 'August' }, { value: 9, label: 'September' },
        { value: 10, label: 'October' }, { value: 11, label: 'November' }, { value: 12, label: 'December' }
    ];

    const currentYear = new Date().getFullYear();
    const years = Array.from({ length: 10 }, (_, i) => currentYear - i);

    const closeModal = () => setModal(prev => ({ ...prev, show: false }));

    const handleBulkGenerate = (e) => {
        e.preventDefault();

        if (bulkData.employee_ids.length === 0) {
            setModal({
                show: true,
                title: 'Selection Required',
                message: 'Please select at least one employee to generate payroll.',
                type: 'warning',
                onConfirm: () => setModal(prev => ({ ...prev, show: false }))
            });
            return;
        }

        router.post(route('salary-postings.bulk-generate'), bulkData, {
            onSuccess: () => setBulkModal(false)
        });
    };

    const handleAutoUpdateApply = (e) => {
        e.preventDefault();

        if (autoUpdateData.employee_ids.length === 0) {
            setModal({
                show: true,
                title: 'Selection Required',
                message: 'Please select at least one employee to update payroll.',
                type: 'warning',
                onConfirm: () => setModal(prev => ({ ...prev, show: false })),
                hideCancel: true
            });
            return;
        }

        const targetMsg = `${autoUpdateData.employee_ids.length} selected employee(s)`;

        setModal({
            show: true,
            title: 'Confirm Auto Update',
            message: `Are you sure you want to automatically update the payroll details for ${targetMsg}? This will recalculate salary, attendance, overtime, and leave details for ${months.find(m => m.value == autoUpdateData.month)?.label} ${autoUpdateData.year}.`,
            type: 'warning',
            onConfirm: () => {
                setModal(prev => ({ ...prev, processing: true }));
                router.post(route('salary-postings.auto-update'), autoUpdateData, {
                    onSuccess: () => {
                        setAutoUpdateModal(false);
                        setAutoUpdateData({
                            company_ids: [],
                            department_ids: [],
                            employee_ids: [],
                            month: month || new Date().getMonth() + 1,
                            year: year || new Date().getFullYear(),
                        });
                        closeModal();
                    },
                    onError: (err) => {
                        console.error(err);
                        setModal(prev => ({ ...prev, processing: false }));
                    },
                    onFinish: () => closeModal()
                });
            }
        });
    };

    const sumComponentMap = (value) => {
        if (!value) return 0;
        if (typeof value === 'number' || typeof value === 'string') {
            return parseFloat(value) || 0;
        }
        return Object.values(value).reduce((sum, amt) => sum + (parseFloat(amt) || 0), 0);
    };

    const allRows = salaryPostings?.data || [];

    const filteredPostings = allRows.filter((posting) => {
        const q = searchQuery.trim().toLowerCase();
        if (!q) return true;
        const empName = String(posting.employee?.name || '').toLowerCase();
        const empCode = String(posting.employee?.employee_code || '').toLowerCase();
        const statusText = String(posting.status || '').toLowerCase();
        return empName.includes(q) || empCode.includes(q) || statusText.includes(q);
    });

    const formatCurrency = (amount) => {
        const num = parseFloat(amount);
        return new Intl.NumberFormat('en-US', {
            style: 'currency',
            currency: currency,
            minimumFractionDigits: 2
        }).format(isNaN(num) ? 0 : num);
    };

        const getStatusStyles = (status) => {
            const s = status?.toLowerCase() || '';
            if (s === 'approved') return {
                bg: 'bg-emerald-500/10',
                text: 'text-emerald-600',
                border: 'border-emerald-500/20',
                icon: <FaCheckCircle size={10} />
            };
                if (s === 'posted') return {
                    bg: 'bg-blue-500/10',
                    text: 'text-blue-600',
                    border: 'border-blue-500/20',
                    icon: <FaFileInvoiceDollar size={10} />
                };
                if (s === 'rejected') return {
                    bg: 'bg-rose-500/10',
                    text: 'text-rose-600',
                    border: 'border-rose-500/20',
                    icon: <FaTimesCircle size={10} />
                };
                return {
                    bg: 'bg-amber-500/10',
                    text: 'text-amber-600',
                    border: 'border-amber-500/20',
                    icon: <FaClock size={10} />
                };
            };

            const handleDelete = (id) => {
                setModal({
                    show: true,
                    title: 'Delete Record',
                    message: 'Are you sure you want to delete this salary record? This action cannot be undone.',
                    type: 'danger',
                    onConfirm: () => {
                        setModal(prev => ({ ...prev, processing: true }));
                        router.delete(route('salary-postings.destroy', id), {
                            onFinish: () => closeModal()
                        });
                    }
                });
            };

    const [selectedIds, setSelectedIds] = useState([]);
    const selectedRecords = allRows.filter((item) => selectedIds.includes(item.id));
    const hasDeletableSelection = selectedRecords.some(
        (item) => (item.status || '').toLowerCase() !== 'approved'
    );
    const hasApprovableSelection = selectedRecords.some(
        (item) => (item.status || '').toLowerCase() !== 'approved'
    );
    const hasActiveFilters = Boolean(searchQuery.trim() || companyId || departmentId || employeeId);

    const resetFilters = () => {
        setSearchQuery('');
        router.get(route('salary-postings.index'), { month, year }, { preserveState: true });
    };

    const toggleSelectAll = (e) => {
        if (e.target.checked) {
            setSelectedIds(allRows.map(p => p.id));
        } else {
            setSelectedIds([]);
        }
    };

    const toggleSelect = (id) => {
        if (selectedIds.includes(id)) {
            setSelectedIds(selectedIds.filter(itemId => itemId !== id));
        } else {
            setSelectedIds([...selectedIds, id]);
        }
    };

    const handleBulkAction = (action) => {
        setModal({
            show: true,
            title: 'Bulk Action',
            message: `Are you sure you want to ${action} ${selectedIds.length} selected records?`,
            type: action === 'delete' ? 'danger' : 'warning',
            onConfirm: () => {
                setModal(prev => ({ ...prev, processing: true }));
                router.post(route('salary-postings.bulk-action'), {
                    ids: selectedIds,
                    action: action
                }, {
                    onSuccess: () => {
                        setSelectedIds([]);
                        closeModal();
                    },
                    onFinish: () => closeModal()
                });
            }
        });
    };

    const totalNetPayroll = allRows.reduce((acc, curr) => acc + parseFloat(curr.net_salary || 0), 0);
    const approvedCount = allRows.filter((p) => (p.status || '').toLowerCase() === 'approved').length;
    const pendingCount = allRows.filter((p) => (p.status || '').toLowerCase() !== 'approved').length;

    return (
        <AuthenticatedLayout>
            <Head title="Salary Management" />

                                                <div className="w-full space-y-5 pb-10">
                                                    {/* Summary KPI Row */}
                                                    <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4">
                                                        <div
                                                            className="rounded-2xl p-5 text-white shadow-md relative overflow-hidden group"
                                                            style={{
                                                                background: 'linear-gradient(135deg, var(--primary-color, #090b4e) 0%, var(--secondary-color, #103c7f) 100%)',
                                                            }}
                                                        >
                                                            <div className="absolute -right-3 -bottom-3 opacity-10 group-hover:scale-110 transition-transform pointer-events-none">
                                                                <FaMoneyBillWave size={72} />
                                                            </div>
                                                            <p className="text-[11px] font-semibold text-white/75 uppercase tracking-wider">Total Net Payroll</p>
                                                            <h3 className="text-2xl font-bold text-white mt-1.5 tabular-nums truncate">
                                                                {formatCurrency(totalNetPayroll)}
                                                            </h3>
                                                            <div className="mt-3 flex items-center gap-2">
                                                                <span className="text-[10px] font-semibold uppercase tracking-wider bg-white/15 border border-white/20 px-2.5 py-0.5 rounded-full text-white">
                                                                    Live Period Total
                                                                </span>
                                                            </div>
                                                        </div>

                    <div className="bg-white rounded-2xl p-5 border border-slate-200 shadow-sm flex flex-col justify-between">
                        <div>
                            <p className="text-[11px] font-semibold text-slate-400 uppercase tracking-wider">Total Records</p>
                            <div className="flex items-baseline gap-2 mt-1.5">
                                <h3 className="text-2xl font-bold text-slate-900 tabular-nums">{salaryPostings.total}</h3>
                                <span className="text-xs text-slate-400">postings</span>
                            </div>
                        </div>
                        <div className="mt-3 flex items-center justify-between gap-2">
                            <div className="flex -space-x-1.5">
                                {allRows.slice(0, 4).map((p, i) => (
                                    <div key={i} className="w-6 h-6 rounded-full border-2 border-white bg-primary-light text-primary flex items-center justify-center text-[10px] font-bold">
                                        {p.employee?.name?.charAt(0)?.toUpperCase() || '?'}
                                    </div>
                                ))}
                            </div>
                            <span className="text-[11px] text-slate-500">
                                {approvedCount} approved &bull; {pendingCount} open
                            </span>
                        </div>
                    </div>

                    <div className="bg-white rounded-2xl p-5 border border-slate-200 shadow-sm flex flex-col justify-between">
                        <div>
                            <p className="text-[11px] font-semibold text-slate-400 uppercase tracking-wider">Payroll Period</p>
                            <h3 className="text-2xl font-bold text-slate-900 mt-1.5 truncate">
                                {months.find(m => m.value == month)?.label || 'Period'}
                            </h3>
                        </div>
                        <p className="text-xs font-semibold text-primary mt-3">Cycle Year: {year}</p>
                    </div>

                    <div className="bg-white rounded-2xl p-5 border border-slate-200 shadow-sm flex flex-col justify-between">
                        <div>
                            <p className="text-[11px] font-semibold text-slate-400 uppercase tracking-wider">Approval Status</p>
                            <div className="flex items-center gap-2 mt-2">
                                <span className={`w-2.5 h-2.5 rounded-full ${pendingCount > 0 ? 'bg-amber-500 animate-pulse' : 'bg-emerald-500'}`} />
                                <span className="text-base font-bold text-slate-900">
                                    {allRows.length === 0
                                        ? 'No Records'
                                        : pendingCount === 0
                                            ? 'All Approved'
                                            : `${pendingCount} Pending Action`}
                                </span>
                            </div>
                        </div>
                        <p className="text-[11px] text-slate-500 mt-3">
                            {approvedCount > 0 ? `${approvedCount} locked against deletion` : 'Draft & pending records editable'}
                        </p>
                    </div>
                </div>

                {/* Unified Action Header & Filter Grid */}
                <div className="bg-white rounded-2xl border border-slate-200 shadow-sm overflow-hidden">
                    {/* Top Row: Title + Selection Actions + Payroll Action Buttons */}
                    <div className="px-5 py-4 border-b border-slate-100 flex flex-col xl:flex-row xl:items-center justify-between gap-3">
                        <div className="flex flex-wrap items-center gap-3">
                            <div>
                                <h2 className="text-base font-bold text-slate-900">Salary Postings</h2>
                                <p className="text-xs text-slate-500">Filter by cycle, branch, department, or employee</p>
                            </div>

                            {selectedIds.length > 0 && (canManagePayroll || canApprovePayroll) && (
                                <div className="inline-flex flex-wrap items-center gap-2 bg-primary-light px-3 py-1.5 rounded-xl border border-primary/20">
                                    <span className="text-xs font-bold text-primary whitespace-nowrap">
                                        {selectedIds.length} selected
                                    </span>
                                    {canApprovePayroll && hasApprovableSelection && (
                                        <button
                                            type="button"
                                            onClick={() => handleBulkAction('approve')}
                                            className="inline-flex items-center gap-1.5 px-2.5 py-1 bg-emerald-600 hover:bg-emerald-700 text-white rounded-lg text-[11px] font-semibold transition-colors whitespace-nowrap"
                                            title="Bulk Approve Selected"
                                        >
                                            <FaCheckCircle size={10} />
                                            <span>Approve</span>
                                        </button>
                                    )}
                                    {canManagePayroll && hasDeletableSelection && (
                                        <button
                                            type="button"
                                            onClick={() => handleBulkAction('delete')}
                                            className="inline-flex items-center gap-1.5 px-2.5 py-1 bg-rose-600 hover:bg-rose-700 text-white rounded-lg text-[11px] font-semibold transition-colors whitespace-nowrap"
                                            title="Bulk Delete Draft/Rejected Selected"
                                        >
                                            <FaTrash size={10} />
                                            <span>Delete</span>
                                        </button>
                                    )}
                                    {!hasApprovableSelection && !hasDeletableSelection && (
                                        <span className="text-[11px] font-medium text-emerald-700 bg-emerald-50 border border-emerald-200 px-2 py-0.5 rounded-md whitespace-nowrap">
                                            Approved (Locked)
                                        </span>
                                    )}
                                </div>
                            )}
                        </div>

                        {canManagePayroll && (
                            <div className="flex flex-wrap items-center gap-2">
                                <a
                                    href={`${route('reports.salary.export.excel')}?month=${month}&year=${year}${companyId ? `&company_id=${companyId}` : ''}${departmentId ? `&department_id=${departmentId}` : ''}`}
                                    target="_blank"
                                    rel="noreferrer"
                                    className="inline-flex items-center gap-1.5 px-3.5 py-2 bg-emerald-600 hover:bg-emerald-700 text-white rounded-xl text-xs font-semibold shadow-sm transition-all whitespace-nowrap"
                                >
                                    <FaFileInvoiceDollar size={12} />
                                    <span>Bank Payment File</span>
                                </a>
                                <button
                                    type="button"
                                    onClick={() => setAutoUpdateModal(true)}
                                    className="inline-flex items-center gap-1.5 px-3.5 py-2 bg-white hover:bg-slate-50 text-slate-700 border border-slate-200 rounded-xl text-xs font-semibold shadow-sm transition-all whitespace-nowrap"
                                >
                                    <FaCalculator size={11} className="text-slate-500" />
                                    <span>Auto Update Payroll</span>
                                </button>
                                <button
                                    type="button"
                                    onClick={() => setBulkModal(true)}
                                    className="inline-flex items-center gap-1.5 px-3.5 py-2 bg-primary-light hover:opacity-90 text-primary border border-primary/20 rounded-xl text-xs font-semibold transition-all whitespace-nowrap"
                                >
                                    <FaCalculator size={11} />
                                    <span>Bulk Generate Payroll</span>
                                </button>
                                <Link
                                    href={route('salary-postings.create')}
                                    className="inline-flex items-center gap-1.5 px-4 py-2 bg-primary hover:brightness-110 text-white rounded-xl text-xs font-semibold shadow-sm transition-all whitespace-nowrap"
                                >
                                    <FaPlus size={10} />
                                    <span>Calculate Salary</span>
                                </Link>
                            </div>
                        )}
                    </div>

                    {/* Bottom Row: Clean 6-Column Labeled Filter Grid */}
                    <div className="px-5 py-3.5 bg-slate-50/75 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-6 gap-3 items-end">
                        <div className={companies.length === 0 ? 'lg:col-span-2' : ''}>
                            <label className="block text-[10px] font-semibold text-slate-500 uppercase tracking-wider mb-1">
                                Search
                            </label>
                            <div className="relative">
                                <FaSearch className="absolute left-3 top-1/2 -translate-y-1/2 text-slate-400" size={11} />
                                <input
                                    type="text"
                                    value={searchQuery}
                                    onChange={(e) => setSearchQuery(e.target.value)}
                                    placeholder="Name, code, status..."
                                    className="w-full h-9 pl-8 pr-3 bg-white border border-slate-200 rounded-lg text-xs text-slate-700 placeholder-slate-400 focus:ring-2 focus:ring-primary/20 focus:border-primary transition-all outline-none"
                                />
                            </div>
                        </div>

                        <div>
                            <label className="block text-[10px] font-semibold text-slate-500 uppercase tracking-wider mb-1">
                                Month
                            </label>
                            <select
                                className="w-full h-9 bg-white border border-slate-200 rounded-lg px-3 text-xs text-slate-700 focus:ring-2 focus:ring-primary/20 focus:border-primary cursor-pointer transition-all"
                                value={month || ''}
                                onChange={(e) => router.get(route('salary-postings.index'), { month: e.target.value, year, company_id: companyId, department_id: departmentId, employee_id: employeeId }, { preserveState: true })}
                            >
                                {months.map(m => <option key={m.value} value={m.value}>{m.label}</option>)}
                            </select>
                        </div>

                        <div>
                            <label className="block text-[10px] font-semibold text-slate-500 uppercase tracking-wider mb-1">
                                Year
                            </label>
                            <select
                                className="w-full h-9 bg-white border border-slate-200 rounded-lg px-3 text-xs text-slate-700 focus:ring-2 focus:ring-primary/20 focus:border-primary cursor-pointer transition-all"
                                value={year || ''}
                                onChange={(e) => router.get(route('salary-postings.index'), { month, year: e.target.value, company_id: companyId, department_id: departmentId, employee_id: employeeId }, { preserveState: true })}
                            >
                                {years.map(y => <option key={y} value={y}>{y}</option>)}
                            </select>
                        </div>

                        {companies.length > 0 && (
                            <div>
                                <label className="block text-[10px] font-semibold text-slate-500 uppercase tracking-wider mb-1">
                                    Company / Branch
                                </label>
                                <select
                                    className="w-full h-9 bg-white border border-slate-200 rounded-lg px-3 text-xs text-slate-700 focus:ring-2 focus:ring-primary/20 focus:border-primary cursor-pointer transition-all"
                                    value={companyId || ''}
                                    onChange={(e) => router.get(route('salary-postings.index'), { month, year, company_id: e.target.value, department_id: '', employee_id: '' }, { preserveState: true })}
                                >
                                    <option value="">All Companies</option>
                                    {companies.map(c => <option key={c.id} value={c.id}>{c.name}</option>)}
                                </select>
                            </div>
                        )}

                        <div>
                            <label className="block text-[10px] font-semibold text-slate-500 uppercase tracking-wider mb-1">
                                Department
                            </label>
                            <select
                                className="w-full h-9 bg-white border border-slate-200 rounded-lg px-3 text-xs text-slate-700 focus:ring-2 focus:ring-primary/20 focus:border-primary cursor-pointer transition-all"
                                value={departmentId || ''}
                                onChange={(e) => router.get(route('salary-postings.index'), { month, year, company_id: companyId, department_id: e.target.value, employee_id: '' }, { preserveState: true })}
                            >
                                <option value="">All Departments</option>
                                {departments
                                    .filter(d => !companyId || d.company_id == companyId)
                                    .map(d => <option key={d.id} value={d.id}>{d.name}</option>)
                                }
                            </select>
                        </div>

                        <div>
                            <div className="flex items-center justify-between mb-1">
                                <label className="block text-[10px] font-semibold text-slate-500 uppercase tracking-wider">
                                    Employee
                                </label>
                                {hasActiveFilters && (
                                    <button
                                        type="button"
                                        onClick={resetFilters}
                                        className="text-[10px] font-semibold text-primary hover:underline"
                                    >
                                        Reset
                                    </button>
                                )}
                            </div>
                            <select
                                className="w-full h-9 bg-white border border-slate-200 rounded-lg px-3 text-xs text-slate-700 focus:ring-2 focus:ring-primary/20 focus:border-primary cursor-pointer transition-all"
                                value={employeeId || ''}
                                onChange={(e) => router.get(route('salary-postings.index'), { month, year, company_id: companyId, department_id: departmentId, employee_id: e.target.value }, { preserveState: true })}
                            >
                                <option value="">All Employees</option>
                                {employees
                                    .filter(emp => (!companyId || emp.company_id == companyId) && (!departmentId || emp.department_id == departmentId))
                                    .map(emp => <option key={emp.id} value={emp.id}>{emp.name}</option>)
                                }
                            </select>
                        </div>
                    </div>
                </div>

                {/* Salary Postings Table */}
                <div className="bg-white rounded-2xl border border-slate-200 shadow-sm overflow-hidden">
                    <div className="overflow-x-auto">
                        <table className="w-full border-separate border-spacing-0">
                            <thead>
                                <tr className="bg-slate-50">
                                    <th className="px-4 py-3 text-left border-b border-slate-100">
                                        <div className="flex items-center gap-2.5">
                                            {(canManagePayroll || canApprovePayroll) && (
                                                <input
                                                    type="checkbox"
                                                    className="w-3.5 h-3.5 rounded border-slate-300 text-primary focus:ring-primary cursor-pointer"
                                                    onChange={toggleSelectAll}
                                                    checked={selectedIds.length === allRows.length && allRows.length > 0}
                                                />
                                            )}
                                            <span className="text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Employee</span>
                                        </div>
                                    </th>
                                    <th className="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider border-b border-slate-100">Salary</th>
                                    <th className="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider border-b border-slate-100">Deductions</th>
                                    <th className="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider border-b border-slate-100">Net Pay</th>
                                    <th className="px-4 py-3 text-left text-[11px] font-semibold text-slate-500 uppercase tracking-wider border-b border-slate-100">Status</th>
                                    <th className="px-4 py-3 text-right text-[11px] font-semibold text-slate-500 uppercase tracking-wider border-b border-slate-100">Actions</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-slate-100">
                                {filteredPostings.length > 0 ? (
                                    filteredPostings.map((posting) => {
                                        const statusStyle = getStatusStyles(posting.status);
                                        const isApproved = (posting.status || '').toLowerCase() === 'approved';
                                        const allowanceTotal = sumComponentMap(posting.allowances);
                                        const deductionTotal = sumComponentMap(posting.deductions) + (parseFloat(posting.leave_deduction) || 0);
                                        const overtimeTotal = parseFloat(posting.overtime_amount) || 0;
                                        return (
                                            <tr key={posting.id} className="group hover:bg-slate-50/80 transition-colors">
                                                <td className="px-4 py-3">
                                                    <div className="flex items-center gap-2.5">
                                                        {(canManagePayroll || canApprovePayroll) && (
                                                            <input
                                                                type="checkbox"
                                                                className="w-3.5 h-3.5 rounded border-slate-300 text-primary focus:ring-primary cursor-pointer"
                                                                checked={selectedIds.includes(posting.id)}
                                                                onChange={() => toggleSelect(posting.id)}
                                                            />
                                                        )}
                                                        <Avatar
                                                            src={posting.employee?.employee_image}
                                                            name={posting.employee?.name}
                                                            size="sm"
                                                            className="rounded-lg ring-1 ring-slate-100"
                                                        />
                                                        <div>
                                                            <span className="text-xs font-semibold text-slate-800 block leading-tight">{posting.employee?.name}</span>
                                                            <p className="text-[10px] text-slate-400 mt-0.5 font-mono">{posting.employee?.employee_code || 'N/A'}</p>
                                                        </div>
                                                    </div>
                                                </td>
                                                <td className="px-4 py-3">
                                                    <p className="text-xs font-semibold tabular-nums text-slate-800">{formatCurrency(posting.basic_salary)}</p>
                                                    <div className="flex flex-wrap items-center gap-x-2 gap-y-0.5 text-[10px] mt-0.5 tabular-nums">
                                                        <span className="text-emerald-600 font-medium">+{formatCurrency(allowanceTotal)} <span className="text-slate-400 font-normal">allowances</span></span>
                                                        {overtimeTotal > 0 && (
                                                            <span className="text-indigo-600 font-medium">+{formatCurrency(overtimeTotal)} OT</span>
                                                        )}
                                                    </div>
                                                </td>
                                                <td className="px-4 py-3">
                                                    <span className="text-xs font-medium tabular-nums text-rose-600">-{formatCurrency(deductionTotal)}</span>
                                                </td>
                                                <td className="px-4 py-3">
                                                    <span className="text-xs font-bold tabular-nums text-slate-900 block">{formatCurrency(posting.net_salary)}</span>
                                                    <p className="text-[10px] text-slate-400 mt-0.5">Net payable</p>
                                                </td>
                                                <td className="px-4 py-3">
                                                    <span className={`inline-flex items-center gap-1 px-2.5 py-1 rounded-full text-[10px] font-semibold uppercase tracking-wide border ${statusStyle.bg} ${statusStyle.text} ${statusStyle.border}`}>
                                                        {statusStyle.icon}
                                                        {posting.status}
                                                    </span>
                                                </td>
                                                <td className="px-4 py-2.5 text-right">
                                                    <div className="flex items-center justify-end gap-1.5">
                                                        <Link
                                                            href={route('salary-postings.show', posting.id)}
                                                            className="p-1.5 text-slate-400 hover:text-primary hover:bg-primary/5 rounded transition-all"
                                                            title="View Details"
                                                        >
                                                            <FaEye size={12} />
                                                        </Link>
                                                        {canManagePayroll && (
                                                            <>
                                                                <Link
                                                                    href={route('salary-postings.edit', posting.id)}
                                                                    className="p-1.5 text-slate-400 hover:text-primary hover:bg-primary/5 rounded transition-all"
                                                                    title="Edit"
                                                                >
                                                                    <FaEdit size={12} />
                                                                </Link>
                                                                {!isApproved && (
                                                                    <button
                                                                        type="button"
                                                                        onClick={() => handleDelete(posting.id)}
                                                                        className="p-1.5 text-slate-400 hover:text-rose-600 hover:bg-rose-50 rounded transition-all"
                                                                        title="Delete"
                                                                    >
                                                                        <FaTrash size={12} />
                                                                    </button>
                                                                )}
                                                            </>
                                                        )}
                                                    </div>
                                                </td>
                                            </tr>
                                        );
                                    })
                                ) : (
                                    <tr>
                                        <td colSpan="6" className="px-6 py-16 text-center">
                                            <div className="flex flex-col items-center justify-center">
                                                <div className="w-14 h-14 bg-slate-50 rounded-lg flex items-center justify-center text-slate-300 mb-4 border border-slate-100">
                                                    <FaFileInvoiceDollar size={24} />
                                                </div>
                                                <h3 className="text-sm font-normal text-slate-400">No salary records found</h3>
                                                <p className="text-xs text-slate-300 mt-1 max-w-xs">
                                                    No records found for the selected period.
                                                </p>
                                                {canManagePayroll && (
                                                    <Link
                                                        href={route('salary-postings.create')}
                                                        className="mt-5 flex items-center gap-1.5 px-4 py-2 bg-primary text-white rounded-lg text-xs font-normal hover:brightness-110 shadow shadow-primary/20 transition-all active:scale-95"
                                                    >
                                                        <FaPlus size={10} />
                                                        Calculate Salary
                                                    </Link>
                                                )}
                                            </div>
                                        </td>
                                    </tr>
                                )}
                            </tbody>
                        </table>
                    </div>

                    {/* Pagination */}
                    {salaryPostings.links && salaryPostings.links.length > 3 && (
                        <div className="bg-slate-50/50 px-4 py-3 border-t border-slate-100 flex items-center justify-between">
                            <p className="text-xs text-slate-400">
                                Total: <span className="font-normal text-slate-600">{salaryPostings.total} records</span>
                            </p>
                            <div className="flex gap-1">
                                {salaryPostings.links.map((link, i) => {
                                    const cleanLabel = String(link.label || '')
                                        .replace(/&laquo;/g, '«')
                                        .replace(/&raquo;/g, '»')
                                        .replace(/<[^>]*>/g, '');
                                    return (
                                        <Link
                                            key={i}
                                            href={link.url || '#'}
                                            className={`px-3 py-1.5 rounded text-xs font-medium transition-all ${link.active ? 'bg-primary text-white shadow shadow-primary/20' :
                                                !link.url ? 'text-slate-300 cursor-not-allowed' : 'text-slate-600 hover:bg-slate-100 hover:text-primary'
                                                }`}
                                        >
                                            {cleanLabel}
                                        </Link>
                                    );
                                })}
                            </div>
                        </div>
                    )}
                </div>
            </div>

            <ConfirmationModal
                show={modal.show}
                onClose={closeModal}
                onConfirm={modal.onConfirm}
                title={modal.title}
                message={modal.message}
                confirmText={modal.type === 'danger' ? 'Delete' : 'Confirm'}
                type={modal.type}
                processing={modal.processing}
            />

            {/* Bulk Generate Modal */}
            {bulkModal && (
                <div className="fixed inset-0 bg-slate-900/50 backdrop-blur-sm z-50 flex items-center justify-center p-4">
                    <div className="bg-white rounded-2xl border border-slate-100 shadow-2xl max-w-md w-full animate-in fade-in zoom-in-95 duration-150">
                        <div className="p-6 border-b border-slate-100 rounded-t-2xl bg-slate-50/50">
                            <h3 className="text-base font-semibold text-slate-800">Bulk Generate Payroll</h3>
                            <p className="text-xs text-slate-500 mt-1.5 leading-relaxed">
                                Initializes monthly payroll drafts for the selected company branch and departments. <strong>Note:</strong> Employees who already have a payroll record for the chosen month will be skipped to protect existing data from overrides.
                            </p>
                        </div>
                        <form onSubmit={handleBulkGenerate} className="p-6 space-y-4">
                            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                <div className="space-y-1">
                                    <label className="text-[10px] font-normal text-slate-400 uppercase tracking-normal">Month</label>
                                    <select
                                        className="w-full rounded-lg border-slate-200 text-xs focus:ring-primary/20 focus:border-primary py-2"
                                        value={bulkData.month}
                                        onChange={(e) => setBulkData({ ...bulkData, month: e.target.value })}
                                        required
                                    >
                                        {months.map(m => <option key={m.value} value={m.value}>{m.label}</option>)}
                                    </select>
                                </div>
                                <div className="space-y-1">
                                    <label className="text-[10px] font-normal text-slate-400 uppercase tracking-normal">Year</label>
                                    <select
                                        className="w-full rounded-lg border-slate-200 text-xs focus:ring-primary/20 focus:border-primary py-2"
                                        value={bulkData.year}
                                        onChange={(e) => setBulkData({ ...bulkData, year: e.target.value })}
                                        required
                                    >
                                        {years.map(y => <option key={y} value={y}>{y}</option>)}
                                    </select>
                                </div>
                            </div>

                            {/* Company Multi-Select Dropdown (Admin Only) */}
                            {companies.length > 0 && (
                                <div className="space-y-1" ref={companyDropRef}>
                                    <label className="text-[10px] font-normal text-slate-400 uppercase tracking-normal">Companies (Branches)</label>
                                    <div className="relative">
                                        <button
                                            type="button"
                                            onClick={() => { setCompanyDropOpen(v => !v); setDeptDropOpen(false); setDeptSearch(''); }}
                                            className="w-full flex items-center justify-between border border-slate-200 rounded-lg px-3 py-2 bg-white text-xs text-slate-700 hover:border-primary/40 focus:outline-none focus:ring-1 focus:ring-primary/20 transition-all"
                                        >
                                            <span className="truncate">
                                                {bulkData.company_ids.length === 0
                                                    ? 'All Companies'
                                                    : bulkData.company_ids.length === companies.length
                                                        ? 'All Companies Selected'
                                                        : `${bulkData.company_ids.length} selected`}
                                            </span>
                                            <FaChevronDown
                                                size={9}
                                                className={`ml-2 text-slate-400 transition-transform duration-200 ${companyDropOpen ? 'rotate-180' : ''}`}
                                            />
                                        </button>

                                        {companyDropOpen && (() => {
                                            const filteredCompanies = companies.filter(c =>
                                                c.name.toLowerCase().includes(companySearch.toLowerCase())
                                            );
                                            return (
                                                <div className="absolute z-20 mt-1 w-full bg-white border border-slate-200 rounded-lg shadow-lg overflow-hidden">
                                                    <div className="px-3 py-2 border-b border-slate-100">
                                                        <div className="relative">
                                                            <FaSearch className="absolute left-2.5 top-1/2 -translate-y-1/2 text-slate-300" size={10} />
                                                            <input
                                                                type="text"
                                                                autoFocus
                                                                placeholder="Search companies..."
                                                                value={companySearch}
                                                                onChange={(e) => setCompanySearch(e.target.value)}
                                                                onClick={(e) => e.stopPropagation()}
                                                                className="w-full pl-7 pr-3 py-1.5 bg-slate-50 border border-slate-200 rounded text-xs text-slate-700 placeholder-slate-400 focus:outline-none focus:ring-1 focus:ring-primary/20 focus:border-primary/40"
                                                            />
                                                        </div>
                                                    </div>
                                                    <div
                                                        className="flex items-center gap-2 px-3 py-2 hover:bg-slate-50 cursor-pointer border-b border-slate-100"
                                                        onClick={() => {
                                                            const allSelected = bulkData.company_ids.length === companies.length;
                                                            setBulkData({ ...bulkData, company_ids: allSelected ? [] : companies.map(c => c.id) });
                                                        }}
                                                    >
                                                        <input
                                                            type="checkbox"
                                                            readOnly
                                                            className="rounded text-primary focus:ring-primary/20 pointer-events-none"
                                                            checked={bulkData.company_ids.length === companies.length && companies.length > 0}
                                                        />
                                                        <span className="text-xs font-semibold text-slate-700">Select All</span>
                                                    </div>
                                                    <div className="max-h-[150px] overflow-y-auto">
                                                        {filteredCompanies.length === 0 ? (
                                                            <p className="px-3 py-2 text-xs text-slate-400">No results found</p>
                                                        ) : filteredCompanies.map(c => (
                                                            <div
                                                                key={c.id}
                                                                className="flex items-center gap-2 px-3 py-2 hover:bg-primary/5 cursor-pointer"
                                                                onClick={() => {
                                                                    const newIds = bulkData.company_ids.includes(c.id)
                                                                        ? bulkData.company_ids.filter(id => id !== c.id)
                                                                        : [...bulkData.company_ids, c.id];
                                                                    setBulkData({ ...bulkData, company_ids: newIds });
                                                                }}
                                                            >
                                                                <input
                                                                    type="checkbox"
                                                                    readOnly
                                                                    className="rounded text-primary focus:ring-primary/20 pointer-events-none"
                                                                    checked={bulkData.company_ids.includes(c.id)}
                                                                />
                                                                <span className="text-xs text-slate-600">{c.name}</span>
                                                            </div>
                                                        ))}
                                                    </div>
                                                </div>
                                            );
                                        })()}
                                    </div>
                                </div>
                            )}

                            {/* Department Multi-Select Dropdown */}
                            <div className="space-y-1" ref={deptDropRef}>
                                <label className="text-[10px] font-normal text-slate-400 uppercase tracking-normal">Departments</label>
                                <div className="relative">
                                    <button
                                        type="button"
                                        onClick={() => { setDeptDropOpen(v => !v); setCompanyDropOpen(false); setCompanySearch(''); }}
                                        className="w-full flex items-center justify-between border border-slate-200 rounded-lg px-3 py-2 bg-white text-xs text-slate-700 hover:border-primary/40 focus:outline-none focus:ring-1 focus:ring-primary/20 transition-all"
                                    >
                                        <span className="truncate">
                                            {(() => {
                                                const visibleDepts = departments.filter(d => bulkData.company_ids.length === 0 || bulkData.company_ids.includes(d.company_id));
                                                if (bulkData.department_ids.length === 0) return 'All Departments';
                                                if (bulkData.department_ids.length === visibleDepts.length) return 'All Departments Selected';
                                                return `${bulkData.department_ids.length} selected`;
                                            })()}
                                        </span>
                                        <FaChevronDown
                                            size={9}
                                            className={`ml-2 text-slate-400 transition-transform duration-200 ${deptDropOpen ? 'rotate-180' : ''}`}
                                        />
                                    </button>

                                    {deptDropOpen && (() => {
                                        const visibleDepts = departments
                                            .filter(d => bulkData.company_ids.length === 0 || bulkData.company_ids.includes(d.company_id))
                                            .filter(d => d.name.toLowerCase().includes(deptSearch.toLowerCase()));
                                        const allVisible = departments.filter(d => bulkData.company_ids.length === 0 || bulkData.company_ids.includes(d.company_id));
                                        return (
                                            <div className="absolute z-20 mt-1 w-full bg-white border border-slate-200 rounded-lg shadow-lg overflow-hidden">
                                                <div className="px-3 py-2 border-b border-slate-100">
                                                    <div className="relative">
                                                        <FaSearch className="absolute left-2.5 top-1/2 -translate-y-1/2 text-slate-300" size={10} />
                                                        <input
                                                            type="text"
                                                            autoFocus
                                                            placeholder="Search departments..."
                                                            value={deptSearch}
                                                            onChange={(e) => setDeptSearch(e.target.value)}
                                                            onClick={(e) => e.stopPropagation()}
                                                            className="w-full pl-7 pr-3 py-1.5 bg-slate-50 border border-slate-200 rounded text-xs text-slate-700 placeholder-slate-400 focus:outline-none focus:ring-1 focus:ring-primary/20 focus:border-primary/40"
                                                        />
                                                    </div>
                                                </div>
                                                <div
                                                    className="flex items-center gap-2 px-3 py-2 hover:bg-slate-50 cursor-pointer border-b border-slate-100"
                                                    onClick={() => {
                                                        const allSelected = bulkData.department_ids.length === allVisible.length;
                                                        setBulkData({ ...bulkData, department_ids: allSelected ? [] : allVisible.map(d => d.id) });
                                                    }}
                                                >
                                                    <input
                                                        type="checkbox"
                                                        readOnly
                                                        className="rounded text-primary focus:ring-primary/20 pointer-events-none"
                                                        checked={allVisible.length > 0 && bulkData.department_ids.length === allVisible.length}
                                                    />
                                                    <span className="text-xs font-semibold text-slate-700">Select All</span>
                                                </div>
                                                <div className="max-h-[150px] overflow-y-auto">
                                                    {visibleDepts.length === 0 ? (
                                                        <p className="px-3 py-2 text-xs text-slate-400">
                                                            {deptSearch ? 'No results found' : 'No departments available'}
                                                        </p>
                                                    ) : visibleDepts.map(d => (
                                                        <div
                                                            key={d.id}
                                                            className="flex items-center gap-2 px-3 py-2 hover:bg-primary/5 cursor-pointer"
                                                            onClick={() => {
                                                                const newIds = bulkData.department_ids.includes(d.id)
                                                                    ? bulkData.department_ids.filter(id => id !== d.id)
                                                                    : [...bulkData.department_ids, d.id];
                                                                setBulkData({ ...bulkData, department_ids: newIds });
                                                            }}
                                                        >
                                                            <input
                                                                type="checkbox"
                                                                readOnly
                                                                className="rounded text-primary focus:ring-primary/20 pointer-events-none"
                                                                checked={bulkData.department_ids.includes(d.id)}
                                                            />
                                                            <span className="text-xs text-slate-600">{d.name}</span>
                                                        </div>
                                                    ))}
                                                </div>
                                            </div>
                                        );
                                    })()}
                                </div>
                            </div>

                            {/* Employee Multi-Select Dropdown */}
                            <div className="space-y-1" ref={bulkEmpDropRef}>
                                <label className="text-[10px] font-normal text-slate-400 uppercase tracking-normal">Employees</label>
                                <div className="relative">
                                    <button
                                        type="button"
                                        onClick={() => { setBulkEmpDropOpen(v => !v); setCompanyDropOpen(false); setDeptDropOpen(false); }}
                                        className="w-full flex items-center justify-between border border-slate-200 rounded-lg px-3 py-2 bg-white text-xs text-slate-700 hover:border-primary/40 focus:outline-none focus:ring-1 focus:ring-primary/20 transition-all"
                                    >
                                        <span className="truncate">
                                            {(() => {
                                                const visibleEmps = employees.filter(emp => {
                                                    const matchesCompany = bulkData.company_ids.length === 0 || bulkData.company_ids.includes(emp.company_id);
                                                    const matchesDept = bulkData.department_ids.length === 0 || bulkData.department_ids.includes(emp.department_id);
                                                    return matchesCompany && matchesDept;
                                                });
                                                if (bulkData.employee_ids.length === 0) return 'Select Employees...';
                                                if (bulkData.employee_ids.length === visibleEmps.length) return 'All Employees Selected';
                                                return `${bulkData.employee_ids.length} selected`;
                                            })()}
                                        </span>
                                        <FaChevronDown
                                            size={9}
                                            className={`ml-2 text-slate-400 transition-transform duration-200 ${bulkEmpDropOpen ? 'rotate-180' : ''}`}
                                        />
                                    </button>

                                    {bulkEmpDropOpen && (() => {
                                        const allVisible = employees.filter(emp => {
                                            const matchesCompany = bulkData.company_ids.length === 0 || bulkData.company_ids.includes(emp.company_id);
                                            const matchesDept = bulkData.department_ids.length === 0 || bulkData.department_ids.includes(emp.department_id);
                                            return matchesCompany && matchesDept;
                                        });
                                        const visibleEmps = allVisible.filter(emp =>
                                            emp.name.toLowerCase().includes(bulkEmpSearch.toLowerCase())
                                        );
                                        return (
                                            <div className="absolute z-20 mt-1 w-full bg-white border border-slate-200 rounded-lg shadow-lg overflow-hidden animate-in fade-in slide-in-from-top-1 duration-150">
                                                <div className="px-3 py-2 border-b border-slate-100">
                                                    <div className="relative">
                                                        <FaSearch className="absolute left-2.5 top-1/2 -translate-y-1/2 text-slate-300" size={10} />
                                                        <input
                                                            type="text"
                                                            autoFocus
                                                            placeholder="Search employees..."
                                                            value={bulkEmpSearch}
                                                            onChange={(e) => setBulkEmpSearch(e.target.value)}
                                                            onClick={(e) => e.stopPropagation()}
                                                            className="w-full pl-7 pr-3 py-1.5 bg-slate-50 border border-slate-200 rounded text-xs text-slate-700 placeholder-slate-400 focus:outline-none focus:ring-1 focus:ring-primary/20 focus:border-primary/40"
                                                        />
                                                    </div>
                                                </div>
                                                <div
                                                    className="flex items-center gap-2 px-3 py-2 hover:bg-slate-50 cursor-pointer border-b border-slate-100"
                                                    onClick={() => {
                                                        const allSelected = bulkData.employee_ids.length === allVisible.length;
                                                        setBulkData({ ...bulkData, employee_ids: allSelected ? [] : allVisible.map(emp => emp.id) });
                                                    }}
                                                >
                                                    <input
                                                        type="checkbox"
                                                        readOnly
                                                        className="rounded text-primary focus:ring-primary/20 pointer-events-none"
                                                        checked={allVisible.length > 0 && bulkData.employee_ids.length === allVisible.length}
                                                    />
                                                    <span className="text-xs font-semibold text-slate-700">Select All</span>
                                                </div>
                                                <div className="max-h-[150px] overflow-y-auto">
                                                    {visibleEmps.length === 0 ? (
                                                        <p className="px-3 py-2 text-xs text-slate-400">
                                                            {bulkEmpSearch ? 'No results found' : 'No employees available'}
                                                        </p>
                                                    ) : visibleEmps.map(emp => (
                                                        <div
                                                            key={emp.id}
                                                            className="flex items-center gap-2 px-3 py-2 hover:bg-primary/5 cursor-pointer"
                                                            onClick={() => {
                                                                const newIds = bulkData.employee_ids.includes(emp.id)
                                                                    ? bulkData.employee_ids.filter(id => id !== emp.id)
                                                                    : [...bulkData.employee_ids, emp.id];
                                                                setBulkData({ ...bulkData, employee_ids: newIds });
                                                            }}
                                                        >
                                                            <input
                                                                type="checkbox"
                                                                readOnly
                                                                className="rounded text-primary focus:ring-primary/20 pointer-events-none"
                                                                checked={bulkData.employee_ids.includes(emp.id)}
                                                            />
                                                            <span className="text-xs text-slate-600">{emp.name} ({emp.employee_code})</span>
                                                        </div>
                                                    ))}
                                                </div>
                                            </div>
                                        );
                                    })()}
                                </div>
                            </div>

                            <div className="flex items-center justify-end gap-2 pt-4 border-t border-slate-100 mt-6">
                                <button
                                    type="button"
                                    onClick={() => setBulkModal(false)}
                                    className="px-4 py-2 border border-slate-200 text-slate-600 rounded-lg text-xs font-normal hover:bg-slate-50 transition-all"
                                >
                                    Cancel
                                </button>
                                <button
                                    type="submit"
                                    className="px-4 py-2 bg-primary text-white rounded-lg text-xs font-normal hover:brightness-110 transition-all flex items-center gap-1.5"
                                >
                                    <FaCalculator size={11} />
                                    Generate
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            )}

            {/* Auto Update Payroll Modal */}
            {autoUpdateModal && (
                <div className="fixed inset-0 z-50 flex items-center justify-center bg-slate-900/60 backdrop-blur-sm p-4">
                    <div className="bg-white rounded-2xl shadow-2xl w-full max-w-md animate-in fade-in zoom-in duration-200">
                        <div className="px-6 py-4 bg-slate-50 border-b border-slate-100 flex items-start justify-between rounded-t-2xl">
                            <div className="pr-4">
                                <h3 className="text-base font-semibold text-slate-900">Auto Update Payroll</h3>
                                <p className="text-xs text-slate-500 mt-1.5 leading-relaxed">
                                    Recalculates basic salary, attendance, leaves, and overtime for selected departments or employees. Existing <strong>Draft</strong> or <strong>Rejected</strong> records will be updated, while finalized <strong>Approved</strong> records will be skipped.
                                </p>
                            </div>
                            <button
                                type="button"
                                onClick={() => setAutoUpdateModal(false)}
                                className="text-slate-400 hover:text-slate-600 transition-colors p-1"
                            >
                                <svg className="w-5 h-5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                                    <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M6 18L18 6M6 6l12 12" />
                                </svg>
                            </button>
                        </div>

                        <form onSubmit={handleAutoUpdateApply} className="p-6 space-y-4">
                            <div className="grid grid-cols-1 gap-4 sm:grid-cols-2">
                                <div className="space-y-1">
                                    <label className="text-[10px] font-normal text-slate-400 uppercase tracking-normal">Month</label>
                                    <select
                                        className="w-full rounded-lg border-slate-200 focus:border-primary focus:ring-primary text-xs bg-slate-50/50 py-2"
                                        value={autoUpdateData.month}
                                        onChange={(e) => setAutoUpdateData({ ...autoUpdateData, month: e.target.value })}
                                    >
                                        {months.map(m => <option key={m.value} value={m.value}>{m.label}</option>)}
                                    </select>
                                </div>
                                <div className="space-y-1">
                                    <label className="text-[10px] font-normal text-slate-400 uppercase tracking-normal">Year</label>
                                    <select
                                        className="w-full rounded-lg border-slate-200 focus:border-primary focus:ring-primary text-xs bg-slate-50/50 py-2"
                                        value={autoUpdateData.year}
                                        onChange={(e) => setAutoUpdateData({ ...autoUpdateData, year: e.target.value })}
                                    >
                                        {years.map(y => <option key={y} value={y}>{y}</option>)}
                                    </select>
                                </div>
                            </div>

                            {/* Company Branch Multi-Select Dropdown (Admin Only) */}
                            {companies.length > 0 && (
                                <div className="space-y-1" ref={autoCompanyDropRef}>
                                    <label className="text-[10px] font-normal text-slate-400 uppercase tracking-normal">Company (Branch)</label>
                                    <div className="relative">
                                        <button
                                            type="button"
                                            onClick={() => { setAutoCompanyDropOpen(v => !v); setAutoDeptDropOpen(false); setEmpDropOpen(false); }}
                                            className="w-full flex items-center justify-between border border-slate-200 rounded-lg px-3 py-2 bg-white text-xs text-slate-700 hover:border-primary/40 focus:outline-none focus:ring-1 focus:ring-primary/20 transition-all"
                                        >
                                            <span className="truncate">
                                                {autoUpdateData.company_ids.length === 0
                                                    ? 'All Companies'
                                                    : autoUpdateData.company_ids.length === companies.length
                                                        ? 'All Companies Selected'
                                                        : `${autoUpdateData.company_ids.length} selected`}
                                            </span>
                                            <FaChevronDown
                                                size={9}
                                                className={`ml-2 text-slate-400 transition-transform duration-200 ${autoCompanyDropOpen ? 'rotate-180' : ''}`}
                                            />
                                        </button>

                                        {autoCompanyDropOpen && (() => {
                                            const filteredCompanies = companies.filter(c =>
                                                c.name.toLowerCase().includes(autoCompanySearch.toLowerCase())
                                            );
                                            return (
                                                <div className="absolute z-20 mt-1 w-full bg-white border border-slate-200 rounded-lg shadow-lg overflow-hidden animate-in fade-in slide-in-from-top-1 duration-150">
                                                    <div className="px-3 py-2 border-b border-slate-100">
                                                        <div className="relative">
                                                            <FaSearch className="absolute left-2.5 top-1/2 -translate-y-1/2 text-slate-300" size={10} />
                                                            <input
                                                                type="text"
                                                                autoFocus
                                                                placeholder="Search companies..."
                                                                value={autoCompanySearch}
                                                                onChange={(e) => setAutoCompanySearch(e.target.value)}
                                                                onClick={(e) => e.stopPropagation()}
                                                                className="w-full pl-7 pr-3 py-1.5 bg-slate-50 border border-slate-200 rounded text-xs text-slate-700 placeholder-slate-400 focus:outline-none focus:ring-1 focus:ring-primary/20 focus:border-primary/40"
                                                            />
                                                        </div>
                                                    </div>
                                                    <div
                                                        className="flex items-center gap-2 px-3 py-2 hover:bg-slate-50 cursor-pointer border-b border-slate-100"
                                                        onClick={() => {
                                                            const allSelected = autoUpdateData.company_ids.length === companies.length;
                                                            setAutoUpdateData({
                                                                ...autoUpdateData,
                                                                company_ids: allSelected ? [] : companies.map(c => c.id),
                                                                department_ids: [],
                                                                employee_ids: []
                                                            });
                                                        }}
                                                    >
                                                        <input
                                                            type="checkbox"
                                                            readOnly
                                                            className="rounded text-primary focus:ring-primary/20 pointer-events-none"
                                                            checked={companies.length > 0 && autoUpdateData.company_ids.length === companies.length}
                                                        />
                                                        <span className="text-xs font-semibold text-slate-700">Select All</span>
                                                    </div>
                                                    <div className="max-h-[150px] overflow-y-auto">
                                                        {filteredCompanies.length === 0 ? (
                                                            <p className="px-3 py-2 text-xs text-slate-400">No results found</p>
                                                        ) : filteredCompanies.map(c => (
                                                            <div
                                                                key={c.id}
                                                                className="flex items-center gap-2 px-3 py-2 hover:bg-primary/5 cursor-pointer"
                                                                onClick={() => {
                                                                    const newIds = autoUpdateData.company_ids.includes(c.id)
                                                                        ? autoUpdateData.company_ids.filter(id => id !== c.id)
                                                                        : [...autoUpdateData.company_ids, c.id];
                                                                    setAutoUpdateData({
                                                                        ...autoUpdateData,
                                                                        company_ids: newIds,
                                                                        department_ids: [],
                                                                        employee_ids: []
                                                                    });
                                                                }}
                                                            >
                                                                <input
                                                                    type="checkbox"
                                                                    readOnly
                                                                    className="rounded text-primary focus:ring-primary/20 pointer-events-none"
                                                                    checked={autoUpdateData.company_ids.includes(c.id)}
                                                                />
                                                                <span className="text-xs text-slate-600">{c.name}</span>
                                                            </div>
                                                        ))}
                                                    </div>
                                                </div>
                                            );
                                        })()}
                                    </div>
                                </div>
                            )}

                            {/* Department Multi-Select Dropdown */}
                            <div className="space-y-1" ref={autoDeptDropRef}>
                                <label className="text-[10px] font-normal text-slate-400 uppercase tracking-normal">Departments</label>
                                <div className="relative">
                                    <button
                                        type="button"
                                        onClick={() => { setAutoDeptDropOpen(v => !v); setEmpDropOpen(false); }}
                                        className="w-full flex items-center justify-between border border-slate-200 rounded-lg px-3 py-2 bg-white text-xs text-slate-700 hover:border-primary/40 focus:outline-none focus:ring-1 focus:ring-primary/20 transition-all"
                                    >
                                        <span className="truncate">
                                            {(() => {
                                                const visibleDepts = departments.filter(d => autoUpdateData.company_ids.length === 0 || autoUpdateData.company_ids.includes(d.company_id));
                                                if (autoUpdateData.department_ids.length === 0) return 'All Departments';
                                                if (autoUpdateData.department_ids.length === visibleDepts.length) return 'All Departments Selected';
                                                return `${autoUpdateData.department_ids.length} selected`;
                                            })()}
                                        </span>
                                        <FaChevronDown
                                            size={9}
                                            className={`ml-2 text-slate-400 transition-transform duration-200 ${autoDeptDropOpen ? 'rotate-180' : ''}`}
                                        />
                                    </button>

                                    {autoDeptDropOpen && (() => {
                                        const allVisibleDepts = departments.filter(d => autoUpdateData.company_ids.length === 0 || autoUpdateData.company_ids.includes(d.company_id));
                                        const filteredDepts = allVisibleDepts.filter(d =>
                                            d.name.toLowerCase().includes(autoDeptSearch.toLowerCase())
                                        );
                                        return (
                                            <div className="absolute z-20 mt-1 w-full bg-white border border-slate-200 rounded-lg shadow-lg overflow-hidden animate-in fade-in slide-in-from-top-1 duration-150">
                                                <div className="px-3 py-2 border-b border-slate-100">
                                                    <div className="relative">
                                                        <FaSearch className="absolute left-2.5 top-1/2 -translate-y-1/2 text-slate-300" size={10} />
                                                        <input
                                                            type="text"
                                                            autoFocus
                                                            placeholder="Search departments..."
                                                            value={autoDeptSearch}
                                                            onChange={(e) => setAutoDeptSearch(e.target.value)}
                                                            onClick={(e) => e.stopPropagation()}
                                                            className="w-full pl-7 pr-3 py-1.5 bg-slate-50 border border-slate-200 rounded text-xs text-slate-700 placeholder-slate-400 focus:outline-none focus:ring-1 focus:ring-primary/20 focus:border-primary/40"
                                                        />
                                                    </div>
                                                </div>
                                                <div
                                                    className="flex items-center gap-2 px-3 py-2 hover:bg-slate-50 cursor-pointer border-b border-slate-100"
                                                    onClick={() => {
                                                        const allSelected = autoUpdateData.department_ids.length === allVisibleDepts.length;
                                                        setAutoUpdateData({
                                                            ...autoUpdateData,
                                                            department_ids: allSelected ? [] : allVisibleDepts.map(d => d.id),
                                                            employee_ids: []
                                                        });
                                                    }}
                                                >
                                                    <input
                                                        type="checkbox"
                                                        readOnly
                                                        className="rounded text-primary focus:ring-primary/20 pointer-events-none"
                                                        checked={allVisibleDepts.length > 0 && autoUpdateData.department_ids.length === allVisibleDepts.length}
                                                    />
                                                    <span className="text-xs font-semibold text-slate-700">Select All</span>
                                                </div>
                                                <div className="max-h-[150px] overflow-y-auto">
                                                    {filteredDepts.length === 0 ? (
                                                        <p className="px-3 py-2 text-xs text-slate-400">{autoDeptSearch ? 'No results found' : 'No departments available'}</p>
                                                    ) : filteredDepts.map(d => (
                                                        <div
                                                            key={d.id}
                                                            className="flex items-center gap-2 px-3 py-2 hover:bg-primary/5 cursor-pointer"
                                                            onClick={() => {
                                                                const newIds = autoUpdateData.department_ids.includes(d.id)
                                                                    ? autoUpdateData.department_ids.filter(id => id !== d.id)
                                                                    : [...autoUpdateData.department_ids, d.id];
                                                                setAutoUpdateData({
                                                                    ...autoUpdateData,
                                                                    department_ids: newIds,
                                                                    employee_ids: []
                                                                });
                                                            }}
                                                        >
                                                            <input
                                                                type="checkbox"
                                                                readOnly
                                                                className="rounded text-primary focus:ring-primary/20 pointer-events-none"
                                                                checked={autoUpdateData.department_ids.includes(d.id)}
                                                            />
                                                            <span className="text-xs text-slate-600">{d.name}</span>
                                                        </div>
                                                    ))}
                                                </div>
                                            </div>
                                        );
                                    })()}
                                </div>
                            </div>

                            {/* Employee Multi-Select Dropdown */}
                            <div className="space-y-1" ref={empDropRef}>
                                <label className="text-[10px] font-normal text-slate-400 uppercase tracking-normal">Employees</label>
                                <div className="relative">
                                    <button
                                        type="button"
                                        onClick={() => { setEmpDropOpen(v => !v); setAutoDeptDropOpen(false); }}
                                        className="w-full flex items-center justify-between border border-slate-200 rounded-lg px-3 py-2 bg-white text-xs text-slate-700 hover:border-primary/40 focus:outline-none focus:ring-1 focus:ring-primary/20 transition-all"
                                    >
                                        <span className="truncate">
                                            {(() => {
                                                const visibleEmps = employees.filter(emp => {
                                                    const matchesCompany = autoUpdateData.company_ids.length === 0 || autoUpdateData.company_ids.includes(emp.company_id);
                                                    const matchesDept = autoUpdateData.department_ids.length === 0 || autoUpdateData.department_ids.includes(emp.department_id);
                                                    return matchesCompany && matchesDept;
                                                });
                                                if (autoUpdateData.employee_ids.length === 0) return 'Select Employees...';
                                                if (autoUpdateData.employee_ids.length === visibleEmps.length) return 'All Employees Selected';
                                                return `${autoUpdateData.employee_ids.length} selected`;
                                            })()}
                                        </span>
                                        <FaChevronDown
                                            size={9}
                                            className={`ml-2 text-slate-400 transition-transform duration-200 ${empDropOpen ? 'rotate-180' : ''}`}
                                        />
                                    </button>

                                    {empDropOpen && (() => {
                                        const allVisible = employees.filter(emp => {
                                            const matchesCompany = autoUpdateData.company_ids.length === 0 || autoUpdateData.company_ids.includes(emp.company_id);
                                            const matchesDept = autoUpdateData.department_ids.length === 0 || autoUpdateData.department_ids.includes(emp.department_id);
                                            return matchesCompany && matchesDept;
                                        });
                                        const visibleEmps = allVisible.filter(emp =>
                                            emp.name.toLowerCase().includes(empSearch.toLowerCase())
                                        );
                                        return (
                                            <div className="absolute z-20 mt-1 w-full bg-white border border-slate-200 rounded-lg shadow-lg overflow-hidden animate-in fade-in slide-in-from-top-1 duration-150">
                                                <div className="px-3 py-2 border-b border-slate-100">
                                                    <div className="relative">
                                                        <FaSearch className="absolute left-2.5 top-1/2 -translate-y-1/2 text-slate-300" size={10} />
                                                        <input
                                                            type="text"
                                                            autoFocus
                                                            placeholder="Search employees..."
                                                            value={empSearch}
                                                            onChange={(e) => setEmpSearch(e.target.value)}
                                                            onClick={(e) => e.stopPropagation()}
                                                            className="w-full pl-7 pr-3 py-1.5 bg-slate-50 border border-slate-200 rounded text-xs text-slate-700 placeholder-slate-400 focus:outline-none focus:ring-1 focus:ring-primary/20 focus:border-primary/40"
                                                        />
                                                    </div>
                                                </div>
                                                <div
                                                    className="flex items-center gap-2 px-3 py-2 hover:bg-slate-50 cursor-pointer border-b border-slate-100"
                                                    onClick={() => {
                                                        const allSelected = autoUpdateData.employee_ids.length === allVisible.length;
                                                        setAutoUpdateData({ ...autoUpdateData, employee_ids: allSelected ? [] : allVisible.map(emp => emp.id) });
                                                    }}
                                                >
                                                    <input
                                                        type="checkbox"
                                                        readOnly
                                                        className="rounded text-primary focus:ring-primary/20 pointer-events-none"
                                                        checked={allVisible.length > 0 && autoUpdateData.employee_ids.length === allVisible.length}
                                                    />
                                                    <span className="text-xs font-semibold text-slate-700">Select All</span>
                                                </div>
                                                <div className="max-h-[150px] overflow-y-auto">
                                                    {visibleEmps.length === 0 ? (
                                                        <p className="px-3 py-2 text-xs text-slate-400">
                                                            {empSearch ? 'No results found' : 'No employees available'}
                                                        </p>
                                                    ) : visibleEmps.map(emp => (
                                                        <div
                                                            key={emp.id}
                                                            className="flex items-center gap-2 px-3 py-2 hover:bg-primary/5 cursor-pointer"
                                                            onClick={() => {
                                                                const newIds = autoUpdateData.employee_ids.includes(emp.id)
                                                                    ? autoUpdateData.employee_ids.filter(id => id !== emp.id)
                                                                    : [...autoUpdateData.employee_ids, emp.id];
                                                                setAutoUpdateData({ ...autoUpdateData, employee_ids: newIds });
                                                            }}
                                                        >
                                                            <input
                                                                type="checkbox"
                                                                readOnly
                                                                className="rounded text-primary focus:ring-primary/20 pointer-events-none"
                                                                checked={autoUpdateData.employee_ids.includes(emp.id)}
                                                            />
                                                            <span className="text-xs text-slate-600">{emp.name} ({emp.employee_code})</span>
                                                        </div>
                                                    ))}
                                                </div>
                                            </div>
                                        );
                                    })()}
                                </div>
                            </div>

                            <div className="flex items-center justify-end gap-2 pt-4 border-t border-slate-100 mt-6">
                                <button
                                    type="button"
                                    onClick={() => setAutoUpdateModal(false)}
                                    className="px-4 py-2 border border-slate-200 text-slate-600 rounded-lg text-xs font-normal hover:bg-slate-50 transition-all"
                                >
                                    Cancel
                                </button>
                                <button
                                    type="submit"
                                    className="px-4 py-2 bg-indigo-600 text-white rounded-lg text-xs font-normal hover:brightness-110 transition-all flex items-center gap-1.5"
                                >
                                    <FaCalculator size={11} />
                                    Apply
                                </button>
                            </div>
                        </form>
                    </div>
                </div>
            )}
        </AuthenticatedLayout>
    );
}
