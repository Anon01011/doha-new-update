import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, usePage, router } from '@inertiajs/react';
import { useState, useMemo, useEffect } from 'react';
import Lightbox from '@/Components/Lightbox';
import Avatar from '@/Components/Avatar';
import Modal from '@/Components/Modal';
import ConfirmationModal from '@/Components/ConfirmationModal';
import { resolveCurrency, resolveCountry } from '@/helpers/currency';
import { employeeRoute } from '@/helpers/employee-routes';
import { formatDate } from '@/helpers/dateHelpers';
import { getEmployeeWeeklyOffInfo, normalizeDateOnly } from '@/helpers/weeklyOff';
import {
    FiUser, FiCreditCard, FiMapPin, FiBriefcase, FiClock, FiDollarSign,
    FiFileText, FiArrowLeft, FiEdit3, FiTrash2, FiCheckCircle,
    FiEye, FiDownload, FiGlobe, FiShield, FiPhone, FiMail, FiCalendar,
    FiLayers, FiInfo, FiPlus, FiAlertCircle, FiCheck, FiX, FiLock,
    FiCopy, FiSearch, FiTrendingUp
} from 'react-icons/fi';

export default function ShowEmployee({
    employee,
    probationLifecycle = null,
    internshipLifecycle = null,
    contractLifecycle = null,
    probation_duration_months = 3,
    can_see_salary = false,
    can_edit_salary = false,
    can_approve_salary = false,
    approve_disabled_reason = null,
    pending_salary_modification = null,
    leaveBalances = []
}) {
    const { appSettings, auth, leaveBalances: pageLeaveBalances = [] } = usePage().props;
    const activeLeaveBalances = (leaveBalances && leaveBalances.length > 0) ? leaveBalances : pageLeaveBalances;
    const isAuthorized = ['admin', 'hr', 'manager'].includes(auth.user?.role || '');
    const { code: currency } = resolveCurrency({ appSettings });
    const appCountry = resolveCountry({ appSettings });
    const isIndiaMode = appCountry === 'IN';
    const isQatarMode = appCountry === 'QA';
    const isAllMode = appCountry === 'ALL';

    const assignedCompanies = useMemo(() => {
        if (employee.companies_list && employee.companies_list.length > 0) {
            return employee.companies_list;
        }
        if (employee.companies && employee.companies.length > 0) {
            return employee.companies;
        }
        if (employee.company) {
            return [employee.company];
        }
        if (employee.company_name) {
            return [{ name: employee.company_name }];
        }
        return [];
    }, [employee]);

    const assignedDepartments = useMemo(() => {
        if (employee.departments_list && employee.departments_list.length > 0) {
            return employee.departments_list;
        }
        if (employee.departments && employee.departments.length > 0) {
            return employee.departments;
        }
        if (employee.department && typeof employee.department === 'object') {
            return [employee.department];
        }
        if (employee.department_name) {
            return [{ name: employee.department_name }];
        }
        return [];
    }, [employee]);

    const categoryLower = (employee.employee_category || '').toLowerCase();

    const { displayPeriod, periodEndDate, periodCountdown } = useMemo(() => {
        let period = null;
        let endDate = null;
        let countdown = null;

        if (categoryLower.includes('contract')) {
            period = employee.contract_duration || contractLifecycle?.duration_label || 'Fixed Contract';
            endDate = employee.contract_expiry_date || contractLifecycle?.end_date;

            const days = contractLifecycle?.days_remaining;
            if (contractLifecycle?.status === 'active' || contractLifecycle?.status === 'expiring_soon' || days !== undefined) {
                const isUrgent = days !== undefined && days <= 30;
                countdown = {
                    label: days !== undefined && days !== null ? `${days}d remaining` : 'Active',
                    tone: isUrgent ? 'rose' : 'blue',
                };
            } else if (contractLifecycle?.status === 'expired') {
                countdown = { label: 'Contract Expired', tone: 'rose' };
            }
        } else if (categoryLower.includes('probation')) {
            period = probationLifecycle?.duration_label || (probation_duration_months ? `${probation_duration_months} Months` : '3 Months');
            endDate = employee.probation_end_date || probationLifecycle?.end_date;

            const days = probationLifecycle?.days_remaining;
            if (probationLifecycle?.status === 'in_progress' || probationLifecycle?.status === 'ending_soon' || days !== undefined) {
                countdown = {
                    label: days !== undefined && days !== null ? `${days}d remaining` : 'Probation Active',
                    tone: (days !== undefined && days <= 15) ? 'amber' : 'emerald',
                };
            } else if (probationLifecycle?.status === 'overdue') {
                countdown = { label: `Overdue by ${days || 0}d`, tone: 'rose' };
            } else if (probationLifecycle?.status === 'extended') {
                countdown = { label: `Extended (${days}d left)`, tone: 'amber' };
            } else if (probationLifecycle?.status === 'confirmed') {
                countdown = { label: 'Confirmed', tone: 'emerald' };
            }
        } else if (categoryLower.includes('intern')) {
            period = internshipLifecycle?.duration_label || 'Internship';
            endDate = employee.internship_end_date || internshipLifecycle?.end_date;
            const days = internshipLifecycle?.days_remaining;

            if (internshipLifecycle?.status === 'in_progress' || internshipLifecycle?.status === 'ending_soon' || days !== undefined) {
                countdown = {
                    label: days !== undefined && days !== null ? `${days}d remaining` : 'In Progress',
                    tone: (days !== undefined && days <= 15) ? 'amber' : 'violet',
                };
            } else if (internshipLifecycle?.status === 'overdue') {
                countdown = { label: 'Internship Ended', tone: 'rose' };
            } else if (internshipLifecycle?.status === 'completed') {
                countdown = { label: 'Completed', tone: 'violet' };
            }
        } else if (categoryLower.includes('permanent')) {
            period = 'Permanent';
            endDate = null;
            countdown = {
                label: employee.confirmation_date ? `Confirmed (${formatDate(employee.confirmation_date)})` : 'Full-Time Permanent',
                tone: 'emerald',
            };
        } else {
            period = employee.contract_duration || 'Standard';
            endDate = employee.contract_expiry_date;
        }

        return { displayPeriod: period, periodEndDate: endDate, periodCountdown: countdown };
    }, [employee, categoryLower, contractLifecycle, probationLifecycle, internshipLifecycle, probation_duration_months]);

    // Human-readable tenure calculation from joined_date
    const tenureLabel = useMemo(() => {
        if (!employee.joined_date) return null;
        const start = new Date(employee.joined_date);
        const now = new Date();
        if (Number.isNaN(start.getTime()) || start > now) return 'Upcoming';
        let months = (now.getFullYear() - start.getFullYear()) * 12 + (now.getMonth() - start.getMonth());
        if (now.getDate() < start.getDate()) months -= 1;
        months = Math.max(0, months);
        const years = Math.floor(months / 12);
        const remMonths = months % 12;
        if (years > 0 && remMonths > 0) return `${years}y ${remMonths}m`;
        if (years > 0) return `${years}y`;
        if (remMonths > 0) return `${remMonths}m`;
        const days = Math.max(1, Math.floor((now - start) / (1000 * 60 * 60 * 24)));
        return `${days}d`;
    }, [employee.joined_date]);

    const todayStr = new Date().toLocaleDateString('en-CA');
    const weeklyOffInfo = useMemo(
        () => getEmployeeWeeklyOffInfo(employee, todayStr, appSettings),
        [employee, todayStr, appSettings],
    );

    const groupedWeeklyOffs = useMemo(() => {
        const raw = employee.weekly_offs || employee.weeklyOffs || [];
        const byDate = {};
        raw.forEach((off) => {
            const effDate = normalizeDateOnly(off.effective_date) || 'Unscheduled';
            if (!byDate[effDate]) byDate[effDate] = [];
            if (off.weekly_off_day && !byDate[effDate].includes(off.weekly_off_day)) {
                byDate[effDate].push(off.weekly_off_day);
            }
        });
        return Object.keys(byDate)
            .sort()
            .reverse()
            .map((date) => ({
                effectiveDate: date,
                days: byDate[date],
            }));
    }, [employee]);

    const [activeTab, setActiveTab] = useState('overview');
    const [lightbox, setLightbox] = useState({ isOpen: false, src: '', title: '', type: 'auto' });

    const [confirmingApproval, setConfirmingApproval] = useState(false);
    const [confirmingDelete, setConfirmingDelete] = useState(false);
    const [processing, setProcessing] = useState(false);
    const [deleting, setDeleting] = useState(false);
    const [leaveTypeFilter, setLeaveTypeFilter] = useState('');
    const [showAllLeaveCards, setShowAllLeaveCards] = useState(false);
    const [docFilter, setDocFilter] = useState('all'); // 'all' | 'uploaded' | 'pending'
    const [copiedKey, setCopiedKey] = useState(null);

    const canDelete = auth.user?.role === 'admin' || auth.user?.roles?.some(r => r.slug === 'admin');

    const handleCopy = (key, text) => {
        if (!text) return;
        navigator.clipboard?.writeText(String(text)).then(() => {
            setCopiedKey(key);
            setTimeout(() => {
                setCopiedKey(prev => (prev === key ? null : prev));
            }, 1600);
        }).catch(() => { });
    };

    const handleApprove = () => setConfirmingApproval(true);

    const confirmApprove = () => {
        setProcessing(true);
        router.post(employeeRoute('employees.approve', employee), {}, {
            onFinish: () => {
                setProcessing(false);
                setConfirmingApproval(false);
            }
        });
    };

    const handleDelete = () => setConfirmingDelete(true);

    const confirmDelete = () => {
        setDeleting(true);
        router.delete(employeeRoute('employees.destroy', employee), {
            onFinish: () => {
                setDeleting(false);
                setConfirmingDelete(false);
            }
        });
    };

    const getFileUrl = (src) => {
        if (!src) return '';
        const trimmed = src.toString().trim();
        if (trimmed.startsWith('http://') || trimmed.startsWith('https://') || trimmed.startsWith('blob:')) {
            return trimmed;
        }
        const clean = trimmed.replace(/^[\\/]+/, '');
        if (clean.startsWith('storage/')) {
            return `/${clean}`;
        }
        return `/storage/${clean}`;
    };

    const openLightbox = (src, title) => {
        if (!src) return;
        const fullUrl = getFileUrl(src);
        const ext = fullUrl.split('?')[0].split('.').pop().toLowerCase();
        let type = 'auto';
        if (['jpg', 'jpeg', 'png', 'gif', 'webp', 'svg'].includes(ext)) {
            type = 'image';
        } else if (ext === 'pdf') {
            type = 'application/pdf';
        } else {
            type = 'other';
        }
        setLightbox({ isOpen: true, src: fullUrl, title, type });
    };

    const getExpiryMeta = (dateValue) => {
        if (!dateValue) return null;
        const parsed = new Date(dateValue);
        if (Number.isNaN(parsed.getTime())) return null;
        const today = new Date();
        today.setHours(0, 0, 0, 0);
        parsed.setHours(0, 0, 0, 0);
        const diffDays = Math.ceil((parsed - today) / (1000 * 60 * 60 * 24));
        if (diffDays < 0) {
            return { label: 'Expired', className: 'bg-rose-50 text-rose-700 border-rose-200' };
        }
        if (diffDays <= 30) {
            return { label: `${diffDays}d left`, className: 'bg-amber-50 text-amber-700 border-amber-200' };
        }
        return { label: 'Valid', className: 'bg-emerald-50 text-emerald-700 border-emerald-200' };
    };

    const getStatusBadge = (status) => {
        const s = (status || 'active').toLowerCase();
        switch (s) {
            case 'active':
                return {
                    heroClass: 'bg-emerald-500/20 border-emerald-400/40 text-emerald-100',
                    bannerClass: 'bg-emerald-500/20 border-emerald-300/40 text-white',
                    lightClass: 'bg-emerald-50 border-emerald-200 text-emerald-700',
                    dot: 'bg-emerald-400',
                    label: 'Active Staff',
                };
            case 'waiting':
                return {
                    heroClass: 'bg-amber-500/20 border-amber-400/40 text-amber-100',
                    bannerClass: 'bg-amber-500/25 border-amber-300/50 text-white',
                    lightClass: 'bg-amber-50 border-amber-200 text-amber-700',
                    dot: 'bg-amber-400',
                    label: 'Pending Approval',
                };
            case 'inactive':
                return {
                    heroClass: 'bg-rose-500/20 border-rose-400/40 text-rose-100',
                    bannerClass: 'bg-rose-500/25 border-rose-300/50 text-white',
                    lightClass: 'bg-rose-50 border-rose-200 text-rose-700',
                    dot: 'bg-rose-400',
                    label: 'Inactive',
                };
            case 'on leave':
                return {
                    heroClass: 'bg-sky-500/20 border-sky-400/40 text-sky-100',
                    bannerClass: 'bg-sky-500/25 border-sky-300/50 text-white',
                    lightClass: 'bg-sky-50 border-sky-200 text-sky-700',
                    dot: 'bg-sky-400',
                    label: 'On Leave',
                };
            default:
                return {
                    heroClass: 'bg-white/15 border-white/25 text-white',
                    dot: 'bg-white',
                    bannerClass: 'bg-white/15 border-white/25 text-white',
                    lightClass: 'bg-slate-100 border-slate-200 text-slate-700',
                    dot: 'bg-slate-400',
                    label: status?.toUpperCase() || 'UNKNOWN',
                };
        }
    };

    const statusStyle = getStatusBadge(employee.manual_status || employee.status);

    const HERO_TONE_CLASSES = {
        emerald: 'bg-emerald-500/20 text-emerald-100 border-emerald-400/35',
        amber: 'bg-amber-500/20 text-amber-100 border-amber-400/35',
        rose: 'bg-rose-500/20 text-rose-100 border-rose-400/35',
        blue: 'bg-sky-500/20 text-sky-100 border-sky-400/35',
        violet: 'bg-white/15 text-white border-white/25',
        const COUNTDOWN_LIGHT_TONES = {
            emerald: 'bg-emerald-50 text-emerald-700 border-emerald-200',
            amber: 'bg-amber-50 text-amber-700 border-amber-200',
            rose: 'bg-rose-50 text-rose-700 border-rose-200',
            blue: 'bg-sky-50 text-sky-700 border-sky-200',
            violet: 'bg-primary-light text-primary border-slate-200',
        };

        // Compute Net Salary
        const basicSalary = parseFloat(employee.basic_salary?.toString().replace(/,/g, '') || 0);
        const salaryStructures = employee.salary_structures || employee.salaryStructures || [];
        let totalAllowances = 0;
        let totalDeductions = 0;

    (employee.salary_structures || employee.salaryStructures || []).forEach(struct => {
            salaryStructures.forEach(struct => {
                const amt = parseFloat(struct.amount) || 0;
                const computedAmt = struct.value_type === 'percentage' ? (basicSalary * amt) / 100 : amt;
                if (struct.component?.type === 'allowance' || struct.type === 'allowance' || struct.type === 'earning') {
                    totalAllowances += computedAmt;
                } else if (struct.component?.type === 'deduction' || struct.type === 'deduction') {
                    totalDeductions += computedAmt;
                }
            });

            const netSalary = Math.max(0, basicSalary + totalAllowances - totalDeductions);

            // Document Items List for Compliance Tab
            const customDocs = (employee.documents || []).map(d => ({
                id: `custom_${d.id}`,
                title: d.document_name || d.document_type?.name || 'Custom Document',
                file: d.file_path || d.file,
                number: null,
                expiry: d.expiry_date,
                category: d.document_type?.name || 'Uploaded Document',
                notes: d.notes
            }));

            const documentsList = [
                ...(isIndiaMode || isAllMode ? [
                    { id: 'aadhar', title: 'Aadhar Card', file: employee.aadhar_file || employee.aadhar_file_path, number: employee.aadhar_number, category: 'Identity (India)' },
                    { id: 'pan', title: 'PAN Card (Tax ID)', file: employee.pan_file || employee.pan_file_path, number: employee.pan_number, category: 'Tax ID (India)' },
                    { id: 'education', title: 'Education Certificate', file: employee.education_doc || employee.education_doc_path, number: null, category: 'Education' },
                    { id: 'relieving', title: 'Relieving / Experience Document', file: employee.relieving_doc || employee.relieving_doc_path, number: null, category: 'Employment Proof' },
                    { id: 'bank', title: 'Bank Passbook / Cheque', file: employee.bank_doc || employee.bank_doc_path, number: employee.bank_account_number, category: 'Banking' },
                ] : []),

                ...(isQatarMode || isAllMode ? [
                    { id: 'qid', title: 'Qatar ID (QID)', file: employee.qid_file || employee.qid_file_path, number: employee.qid_number, expiry: employee.qid_expiry_date, category: 'Identity (Qatar)' },
                    { id: 'passport', title: 'Passport Document', file: employee.passport_file || employee.passport_file_path, number: employee.passport_number, expiry: employee.passport_expiry_date, category: 'Passport' },
                    { id: 'health', title: 'Health Card', file: employee.health_card_file || employee.health_card_file_path, number: employee.health_card_number, expiry: employee.health_card_expiry_date, category: 'Medical' },
                    { id: 'food', title: 'Food Handler Certificate', file: employee.food_handler_file || employee.food_handler_file_path, expiry: employee.food_handler_expiry_date, category: 'Hygiene Card' },
                ] : []),

                { id: 'resume', title: 'Curriculum Vitae (Resume)', file: employee.resume_doc || employee.resume_doc_path, category: 'CV / Profile' },
                { id: 'agreement', title: 'Signed Contract / Agreement', file: employee.agreement_doc || employee.agreement_doc_path, category: 'Employment Contract' },
                { id: 'other', title: 'Other Supporting Documents', file: employee.other_docs || employee.other_docs_path, category: 'Miscellaneous' },

                ...customDocs
            ];

            const attachedDocsCount = documentsList.filter(d => d.file || d.number).length;
            const attachedDocsCount = documentsList.filter(d => Boolean(d.file)).length;
            const pendingDocsCount = documentsList.length - attachedDocsCount;
            const filteredDocuments = documentsList.filter(d => {
                if (docFilter === 'uploaded') return Boolean(d.file);
                if (docFilter === 'pending') return !d.file;
                return true;
            });

            const canViewSalary = Boolean(can_see_salary);

            const [salaryActionModal, setSalaryActionModal] = useState({
                isOpen: false,
                type: 'approve',
                notes: '',
                processing: false,
            });

            const submitSalaryAction = () => {
                if (!pending_salary_modification) return;
                setSalaryActionModal(prev => ({ ...prev, processing: true }));
                const endpoint = salaryActionModal.type === 'approve'
                    ? route('salary-modifications.approve', pending_salary_modification.id)
                    : route('salary-modifications.reject', pending_salary_modification.id);

                router.post(endpoint, { notes: salaryActionModal.notes }, {
                    onSuccess: () => {
                        setSalaryActionModal({ isOpen: false, type: 'approve', notes: '', processing: false });
                    },
                    onFinish: () => {
                        setSalaryActionModal(prev => ({ ...prev, processing: false }));
                    }
                });
            };

            useEffect(() => {
                if (!canViewSalary && activeTab === 'salary') {
                    setActiveTab('overview');
                }
            }, [canViewSalary, activeTab]);

            const TABS = [
                { id: 'overview', label: 'Profile Overview', icon: FiUser },
                { id: 'work', label: 'Work & Placement', icon: FiBriefcase },
                ...(canViewSalary ? [{ id: 'salary', label: 'Salary & Banking', icon: FiDollarSign }] : []),
                { id: 'documents', label: 'Documents', count: attachedDocsCount, icon: FiFileText },
                { id: 'schedule', label: 'Schedule & Offs', icon: FiClock },
            ];

            const weeklyOffSourceLabels = {
                staff: 'Custom Staff Override',
                staff: 'Staff Override',
                branch: 'Branch Weekly Off',
                branch_setting: 'Branch Attendance Settings',
                global_setting: 'Global Attendance Settings',
                branch_setting: 'Branch Settings',
                global_setting: 'Global Settings',
                none: 'Not Configured',
            };

            const primaryBranchName = assignedCompanies.length > 0
                ? assignedCompanies.map(c => c.name).join(', ')
                : (employee.company?.name || employee.company_name || 'Main Company Branch');

            const hasExitDetails = Boolean(employee.exit_status || employee.exit_date || employee.exit_reason);

            return (
                <AuthenticatedLayout>
                    <Head title={`Employee - ${employee.name}`} />

                    <div className="w-full space-y-5 pb-12">

                        {/* Theme-Branded Hero Header Card */}
                        <div
                            className="rounded-2xl shadow-lg overflow-hidden relative text-white"
                            style={{
                                background: 'linear-gradient(135deg, var(--primary-color, #090b4e) 0%, var(--secondary-color, #103c7f) 100%)',
                            }}
                        >
                            {/* Subtle Accent Ambient Glows */}
                            {/* ================================================================= */}
                            {/* EXECUTIVE PROFILE HEADER CARD (Theme Cover + Clean Surface + Tabs) */}
                            {/* ================================================================= */}
                            <div className="bg-white rounded-2xl border border-slate-200 shadow-sm overflow-hidden">

                                {/* 1. Compact Theme Gradient Cover Strip */}
                                <div
                                    className="absolute -top-24 -right-24 w-80 h-80 rounded-full blur-3xl opacity-20 pointer-events-none"
                                    style={{ backgroundColor: 'var(--accent-color, #818cf8)' }}
                                />
                                <div
                                    className="absolute -bottom-24 left-1/4 w-72 h-72 rounded-full blur-3xl opacity-15 pointer-events-none"
                                    style={{ backgroundColor: 'var(--accent-color, #818cf8)' }}
                                />
                                className="relative px-5 sm:px-7 pt-5 pb-14 text-white overflow-hidden"
                                style={{
                                    background: 'linear-gradient(135deg, var(--primary-color, #090b4e) 0%, var(--secondary-color, #103c7f) 100%)',
                                }}
                    >
                                {/* Subtle Ambient Accent Glows */}
                                <div
                                    className="absolute -top-20 -right-16 w-72 h-72 rounded-full blur-3xl opacity-25 pointer-events-none"
                                    style={{ backgroundColor: 'var(--accent-color, #818cf8)' }}
                                />
                                <div
                                    className="absolute -bottom-24 left-1/3 w-64 h-64 rounded-full blur-3xl opacity-15 pointer-events-none"
                                    style={{ backgroundColor: 'var(--accent-color, #818cf8)' }}
                                />

                                {/* Top Bar inside Hero: Back Link + Status + Crisp Single-Line Toolbar */}
                                <div className="px-5 sm:px-7 pt-5 pb-4 flex flex-wrap items-center justify-between gap-3 border-b border-white/10 relative z-10">
                                    <Link
                                        href={route('employees.index')}
                                        className="inline-flex items-center gap-2 text-xs font-medium text-white/90 hover:text-white bg-white/10 hover:bg-white/15 border border-white/15 px-3.5 py-2 rounded-xl transition-all whitespace-nowrap"
                                    >
                                        <FiArrowLeft className="w-3.5 h-3.5 shrink-0" />
                                        <span>Back to Employee Directory</span>
                                    </Link>

                                    <div className="flex flex-wrap items-center gap-2.5">
                                        <span className={`inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl text-xs font-semibold border backdrop-blur-sm whitespace-nowrap ${statusStyle.heroClass}`}>
                                            <span className={`w-2 h-2 rounded-full ${statusStyle.dot}`} />
                                            <span>{statusStyle.label}</span>
                                        </span>

                                        {employee.manual_status === 'waiting' && isAuthorized && (
                                            <button
                                                type="button"
                                                onClick={handleApprove}
                                                disabled={processing}
                                                className="inline-flex items-center gap-1.5 px-4 py-2 bg-emerald-500 hover:bg-emerald-600 text-white rounded-xl text-xs font-semibold shadow-sm transition-all whitespace-nowrap"
                                            >
                                                <FiCheckCircle className="w-4 h-4 shrink-0" />
                                                <span>Approve Profile</span>
                                            </button>
                                        )}

                                        {/* Cover Top Toolbar: Single-Line Navigation & Actions */}
                                        <div className="relative z-10 flex flex-wrap items-center justify-between gap-3">
                                            <Link
                                                href={employeeRoute('employees.edit', employee)}
                                                className="inline-flex items-center gap-2 px-4 py-2 bg-white hover:bg-slate-50 text-primary rounded-xl text-xs font-semibold shadow-md transition-all whitespace-nowrap"
                                                href={route('employees.index')}
                                                className="inline-flex items-center gap-2 text-xs font-semibold text-white/95 hover:text-white bg-white/10 hover:bg-white/20 border border-white/15 px-3.5 py-2 rounded-xl backdrop-blur-sm transition-all whitespace-nowrap"
                                            >
                                                <FiEdit3 className="w-3.5 h-3.5 shrink-0" />
                                                <span>Edit Profile</span>
                                                <FiArrowLeft className="w-3.5 h-3.5 shrink-0" />
                                                <span>Back to Employee Directory</span>
                                            </Link>

                                            {canDelete && (
                                <button
                                    type="button"
                                    onClick={handleDelete}
                                    disabled={deleting}
                                    className="p-2 bg-white/10 hover:bg-rose-500 text-white rounded-xl border border-white/20 hover:border-rose-400 transition-colors shrink-0"
                                    title="Delete Employee"
                            <div className="flex flex-wrap items-center gap-2">
                                <span className={`inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl text-xs font-semibold border backdrop-blur-sm whitespace-nowrap ${statusStyle.bannerClass}`}>
                                    <span className={`w-2 h-2 rounded-full ${statusStyle.dot}`} />
                                    <span>{statusStyle.label}</span>
                                </span>

                                {employee.manual_status === 'waiting' && isAuthorized && (
                                    <button
                                        type="button"
                                        onClick={handleApprove}
                                        disabled={processing}
                                        className="inline-flex items-center gap-1.5 px-4 py-2 bg-emerald-500 hover:bg-emerald-600 text-white rounded-xl text-xs font-semibold shadow-sm transition-all whitespace-nowrap"
                                    >
                                        <FiCheckCircle className="w-3.5 h-3.5 shrink-0" />
                                        <span>Approve Profile</span>
                                    </button>
                                )}

                                <Link
                                    href={employeeRoute('employees.edit', employee)}
                                    className="inline-flex items-center gap-2 px-4 py-2 bg-white hover:bg-slate-50 text-primary rounded-xl text-xs font-bold shadow-md transition-all whitespace-nowrap"
                                >
                                    <FiTrash2 className="w-4 h-4" />
                                </button>
                            )}
                        </div>
                    </div>
                                        <FiEdit3 className="w-3.5 h-3.5 shrink-0" />
                                        <span>Edit Profile</span>
                                    </Link>

                                    {/* Hero Main Body: Avatar + Identity + Salary Highlight */}
                                    <div className="px-5 sm:px-7 py-6 flex flex-col lg:flex-row lg:items-center justify-between gap-6 relative z-10">
                                        <div className="flex flex-col sm:flex-row items-center sm:items-center gap-5 text-center sm:text-left min-w-0">
                                            {/* Avatar Frame */}
                                            <div className="relative shrink-0">
                                                <div className="w-24 h-24 sm:w-28 sm:h-28 rounded-2xl overflow-hidden border-2 border-white/30 bg-white/10 shadow-xl flex items-center justify-center backdrop-blur-sm">
                                                    <Avatar
                                                        src={employee.employee_image}
                                                        name={employee.name}
                                                        size="xl"
                                                    />
                                                </div>
                                                {employee.employee_image && (
                                                    { canDelete && (
                                                        <button
                                                            type="button"
                                                            onClick={() => openLightbox(employee.employee_image, `${employee.name} - Profile Photo`)}
                                                            className="absolute -bottom-1.5 -right-1.5 p-1.5 bg-white text-primary hover:bg-slate-100 rounded-lg shadow-md border border-white/60 transition-all"
                                                            title="View Full Photo"
                                                            onClick={handleDelete}
                                                            disabled={deleting}
                                                            className="p-2 bg-white/10 hover:bg-rose-500 text-white rounded-xl border border-white/20 hover:border-rose-400 transition-colors shrink-0"
                                                            title="Delete Employee"
                                                        >
                                                            <FiEye className="w-3.5 h-3.5" />
                                                            <FiTrash2 className="w-4 h-4" />
                                                        </button>
                                                    )}
                                            </div>
                                        </div>
                                    </div>

                                    {/* Identity Info */}
                                    <div className="space-y-2 min-w-0">
                                        <div className="flex flex-wrap items-center justify-center sm:justify-start gap-2.5">
                                            <h1 className="text-2xl sm:text-3xl font-bold text-white tracking-tight capitalize">
                                                {employee.name}
                                            </h1>
                                            {employee.employee_code && (
                                                <span className="px-2.5 py-0.5 bg-white/15 text-white rounded-md text-xs font-mono font-semibold border border-white/20">
                                                    {employee.employee_code}
                                                </span>
                    {/* 2. White Profile Identity + Quick Snapshot Surface */}
                                            <div className="px-5 sm:px-7 pb-6">
                                                <div className="flex flex-col xl:flex-row xl:items-end justify-between gap-6">

                                                    {/* Left: Overlapping Avatar + Name & Breadcrumb */}
                                                    <div className="flex flex-col sm:flex-row sm:items-end gap-5 min-w-0">
                                                        <div className="relative -mt-12 sm:-mt-14 shrink-0 self-start">
                                                            <div className="w-24 h-24 sm:w-28 sm:h-28 rounded-2xl overflow-hidden ring-4 ring-white bg-white shadow-lg flex items-center justify-center border border-slate-200">
                                                                <Avatar
                                                                    src={employee.employee_image}
                                                                    name={employee.name}
                                                                    size="xl"
                                                                />
                                                            </div>
                                                            {employee.employee_image && (
                                                                <button
                                                                    type="button"
                                                                    onClick={() => openLightbox(employee.employee_image, `${employee.name} - Profile Photo`)}
                                                                    className="absolute -bottom-1.5 -right-1.5 p-1.5 bg-white text-primary hover:bg-slate-50 rounded-lg shadow-md border border-slate-200 transition-all"
                                                                    title="View Full Photo"
                                                                >
                                                                    <FiEye className="w-3.5 h-3.5" />
                                                                </button>
                                                            )}
                                                            {periodCountdown && (
                                                                <span className={`inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full text-[11px] font-semibold border ${HERO_TONE_CLASSES[periodCountdown.tone] || HERO_TONE_CLASSES.emerald}`}>
                                                                    <span className="w-1.5 h-1.5 rounded-full bg-current" />
                                                                    <span>{periodCountdown.label}</span>
                                                                </span>
                                                            )}
                                                        </div>

                                                        <p className="text-sm text-white/85 font-medium">
                                                            <span>{employee.designation || 'Staff'}</span>
                                                            <span className="mx-2 text-white/40">&bull;</span>
                                                            <span className="text-white font-semibold">{primaryBranchName}</span>
                                                            {assignedDepartments.length > 0 && (
                                                                <>
                                                                    <span className="mx-2 text-white/40">&bull;</span>
                                                                    <span className="text-white/80">{assignedDepartments.map(d => d.name).join(', ')}</span>
                                                                </>
                                                            )}
                                                        </p>
                                                        <div className="space-y-2 pt-1 sm:pt-3 min-w-0">
                                                            <div className="flex flex-wrap items-center gap-2">
                                                                <h1 className="text-2xl sm:text-[26px] font-bold text-slate-900 tracking-tight capitalize leading-tight">
                                                                    {employee.name}
                                                                </h1>

                                                                {/* Clean Contact Links */}
                                                                <div className="flex flex-wrap items-center justify-center sm:justify-start gap-x-5 gap-y-1.5 pt-0.5 text-xs text-white/85">
                                                                    {employee.mobile && (
                                                                        <a href={`tel:${employee.mobile}`} className="inline-flex items-center gap-1.5 hover:text-white transition-colors">
                                                                            <FiPhone className="w-3.5 h-3.5 opacity-80 shrink-0" />
                                                                            <span>{employee.mobile}</span>
                                                                        </a>
                                                                    )}
                                                                    {employee.email && (
                                                                        <a href={`mailto:${employee.email}`} className="inline-flex items-center gap-1.5 hover:text-white transition-colors">
                                                                            <FiMail className="w-3.5 h-3.5 opacity-80 shrink-0" />
                                                                            <span>{employee.email}</span>
                                                                        </a>
                                                                    )}
                                                                    {employee.location && (
                                                                        <span className="inline-flex items-center gap-1.5 capitalize">
                                                                            <FiMapPin className="w-3.5 h-3.5 opacity-80 shrink-0" />
                                                                            <span>{employee.location}</span>
                                                                        </span>
                                                                    )}
                                                                    {employee.employee_code && (
                                                                        <button
                                                                            type="button"
                                                                            onClick={() => handleCopy('code', employee.employee_code)}
                                                                            className="inline-flex items-center gap-1.5 px-2.5 py-0.5 bg-slate-100 hover:bg-slate-200/80 text-slate-700 rounded-md text-xs font-mono font-semibold border border-slate-200 transition-colors"
                                                                            title="Click to copy employee code"
                                                                        >
                                                                            <span>{employee.employee_code}</span>
                                                                            {copiedKey === 'code' ? (
                                                                                <FiCheck className="w-3 h-3 text-emerald-600" />
                                                                            ) : (
                                                                                <FiCopy className="w-3 h-3 text-slate-400" />
                                                                            )}
                                                                        </button>
                                                                    )}

                                                                    {periodCountdown && (
                                                                        <span className={`inline-flex items-center gap-1.5 px-2.5 py-0.5 rounded-full text-[11px] font-semibold border ${COUNTDOWN_LIGHT_TONES[periodCountdown.tone] || COUNTDOWN_LIGHT_TONES.emerald}`}>
                                                                            <span className="w-1.5 h-1.5 rounded-full bg-current" />
                                                                            <span>{periodCountdown.label}</span>
                                                                        </span>
                                                                    )}
                                                                </div>

                                                                <div className="flex flex-wrap items-center gap-x-2 gap-y-1 text-sm text-slate-600">
                                                                    <span className="font-semibold text-slate-800">{employee.designation || 'Staff'}</span>
                                                                    <span className="text-slate-300">&bull;</span>
                                                                    <span className="font-semibold text-primary">{primaryBranchName}</span>
                                                                    {assignedDepartments.length > 0 && (
                                                                        <>
                                                                            <span className="text-slate-300">&bull;</span>
                                                                            <span className="text-slate-500">{assignedDepartments.map(d => d.name).join(', ')}</span>
                                                                        </>
                                                                    )}
                                                                </div>

                                                                {/* Clean Interactive Contact Line */}
                                                                <div className="flex flex-wrap items-center gap-x-4 gap-y-1.5 pt-0.5 text-xs text-slate-500">
                                                                    {employee.mobile && (
                                                                        <a
                                                                            href={`tel:${employee.mobile}`}
                                                                            className="inline-flex items-center gap-1.5 text-slate-600 hover:text-primary transition-colors"
                                                                        >
                                                                            <FiPhone className="w-3.5 h-3.5 text-slate-400 shrink-0" />
                                                                            <span className="font-medium">{employee.mobile}</span>
                                                                        </a>
                                                                    )}
                                                                    {employee.email && (
                                                                        <a
                                                                            href={`mailto:${employee.email}`}
                                                                            className="inline-flex items-center gap-1.5 text-slate-600 hover:text-primary transition-colors"
                                                                        >
                                                                            <FiMail className="w-3.5 h-3.5 text-slate-400 shrink-0" />
                                                                            <span className="font-medium">{employee.email}</span>
                                                                        </a>
                                                                    )}
                                                                    {employee.location && (
                                                                        <span className="inline-flex items-center gap-1.5 text-slate-600 capitalize">
                                                                            <FiMapPin className="w-3.5 h-3.5 text-slate-400 shrink-0" />
                                                                            <span className="font-medium">{employee.location}</span>
                                                                        </span>
                                                                    )}
                                                                </div>
                                                            </div>
                                                        </div>
                                                    </div>

                                                    {/* Right: Frosted Glass Pay Highlight */}
                                                    {canViewSalary && (
                                                        <div className="bg-white/10 backdrop-blur-md border border-white/20 rounded-2xl px-5 py-4 shrink-0 min-w-[230px] flex flex-col justify-center">
                                                            <span className="text-[10px] font-semibold text-white/75 uppercase tracking-wider">
                                                                Net Take-Home Pay
                                                            </span>
                                                            <span className="text-2xl font-bold text-white mt-1 tabular-nums">
                                                                {currency} {netSalary.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}
                                                            </span>
                                                            <span className="text-[11px] text-white/80 mt-1">
                                                                Payment Mode: <span className="text-white font-semibold">{employee.payment_type || 'Bank Transfer'}</span>
                                                            </span>
                                                        </div>
                                                    )}
                                                </div>
                                                {/* Right: Balanced Quick Stat Strip */}
                                                <div className="grid grid-cols-2 sm:grid-cols-4 xl:flex items-stretch gap-2.5 pt-2 xl:pt-3 shrink-0">
                                                    <div className="px-3.5 py-2.5 rounded-xl bg-slate-50 border border-slate-200/80 min-w-[115px]">
                                                        <span className="text-[10px] font-semibold uppercase tracking-wider text-slate-400 block">
                                                            Category
                                                        </span>
                                                        <span className="text-xs font-bold text-slate-800 capitalize mt-0.5 block truncate">
                                                            {employee.employee_category || 'Not Set'}
                                                        </span>
                                                        <span className="text-[11px] text-slate-500 block truncate">
                                                            {displayPeriod}
                                                        </span>
                                                    </div>

                                                    {/* Bottom Integrated Employment Meta Strip inside Hero */}
                                                    <div className="bg-black/20 backdrop-blur-sm border-t border-white/10 px-5 sm:px-7 py-3.5 grid grid-cols-2 lg:grid-cols-4 gap-4 relative z-10">
                                                        <div className="flex items-center gap-3 min-w-0">
                                                            <div className="w-8 h-8 rounded-lg bg-white/10 border border-white/15 flex items-center justify-center text-white shrink-0">
                                                                <FiLayers className="w-4 h-4" />
                                                            </div>
                                                            <div className="min-w-0">
                                                                <span className="text-[10px] font-semibold uppercase tracking-wider text-white/60 block">Category</span>
                                                                <span className="text-xs font-semibold text-white capitalize truncate block">{employee.employee_category || 'Not Set'}</span>
                                                            </div>
                                                        </div>
                                                        <div className="px-3.5 py-2.5 rounded-xl bg-slate-50 border border-slate-200/80 min-w-[115px]">
                                                            <span className="text-[10px] font-semibold uppercase tracking-wider text-slate-400 block">
                                                                Tenure / Joined
                                                            </span>
                                                            <span className="text-xs font-bold text-slate-800 mt-0.5 block truncate">
                                                                {tenureLabel || 'Not Set'}
                                                            </span>
                                                            <span className="text-[11px] text-slate-500 block truncate">
                                                                {employee.joined_date ? formatDate(employee.joined_date) : 'No join date'}
                                                            </span>
                                                        </div>

                                                        <div className="flex items-center gap-3 min-w-0">
                                                            <div className="w-8 h-8 rounded-lg bg-white/10 border border-white/15 flex items-center justify-center text-white shrink-0">
                                                                <FiClock className="w-4 h-4" />
                                                            </div>
                                                            <div className="min-w-0">
                                                                <span className="text-[10px] font-semibold uppercase tracking-wider text-white/60 block">Employment Period</span>
                                                                <span className="text-xs font-semibold text-white truncate block">{displayPeriod || 'None'}</span>
                                                            </div>
                                                        </div>
                                                        <div className="px-3.5 py-2.5 rounded-xl bg-slate-50 border border-slate-200/80 min-w-[125px]">
                                                            <span className="text-[10px] font-semibold uppercase tracking-wider text-slate-400 block">
                                                                Weekly Off
                                                            </span>
                                                            <span className="text-xs font-bold text-slate-800 mt-0.5 block truncate" title={weeklyOffInfo.days.join(', ')}>
                                                                {weeklyOffInfo.days.length > 0 ? weeklyOffInfo.days.map(d => d.slice(0, 3)).join(', ') : 'None'}
                                                            </span>
                                                            <span className="text-[11px] text-slate-500 block truncate">
                                                                {weeklyOffSourceLabels[weeklyOffInfo.source] || 'Default'}
                                                            </span>
                                                        </div>

                                                        <div className="flex items-center gap-3 min-w-0">
                                                            <div className="w-8 h-8 rounded-lg bg-white/10 border border-white/15 flex items-center justify-center text-white shrink-0">
                                                                <FiCalendar className="w-4 h-4" />
                                                                {canViewSalary ? (
                                                                    <div className="px-4 py-2.5 rounded-xl bg-primary-light border border-slate-200 min-w-[155px]">
                                                                        <span className="text-[10px] font-bold uppercase tracking-wider text-primary block">
                                                                            Net Take-Home
                                                                        </span>
                                                                        <span className="text-sm font-bold text-slate-900 mt-0.5 block tabular-nums truncate">
                                                                            {currency} {netSalary.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}
                                                                        </span>
                                                                        <span className="text-[11px] text-slate-600 block truncate">
                                                                            {employee.payment_type || 'Bank Transfer'}
                                                                        </span>
                                                                    </div>
                                                                ) : (
                                                                    <div className="px-3.5 py-2.5 rounded-xl bg-slate-50 border border-slate-200/80 min-w-[125px]">
                                                                        <span className="text-[10px] font-semibold uppercase tracking-wider text-slate-400 block">
                                                                            End / Expiry
                                                                        </span>
                                                                        <span className="text-xs font-bold text-slate-800 mt-0.5 block truncate">
                                                                            {periodEndDate ? formatDate(periodEndDate) : (categoryLower.includes('permanent') ? 'No Expiry' : 'Not Set')}
                                                                        </span>
                                                                        <span className="text-[11px] text-slate-500 block truncate">
                                                                            {employee.shift || 'Default Shift'}
                                                                        </span>
                                                                    </div>
                                                                )}
                                                            </div>
                                                            <div className="min-w-0">
                                                                <span className="text-[10px] font-semibold uppercase tracking-wider text-white/60 block">End / Expiry Date</span>
                                                                <span className="text-xs font-semibold text-white truncate block">
                                                                    {periodEndDate ? formatDate(periodEndDate) : (categoryLower.includes('permanent') ? 'No Expiry' : 'Not Set')}
                                                                </span>
                                                            </div>
                                                        </div>
                                                    </div>

                                                    <div className="flex items-center gap-3 min-w-0">
                                                        <div className="w-8 h-8 rounded-lg bg-white/10 border border-white/15 flex items-center justify-center text-white shrink-0">
                                                            <FiCalendar className="w-4 h-4" />
                                                        </div>
                                                        <div className="min-w-0">
                                                            <span className="text-[10px] font-semibold uppercase tracking-wider text-white/60 block">Weekly Off Days</span>
                                                            <span className="text-xs font-semibold text-white truncate block" title={`${weeklyOffInfo.days.join(', ') || 'None'} (${weeklyOffSourceLabels[weeklyOffInfo.source] || 'Default'})`}>
                                                                {weeklyOffInfo.days.length > 0 ? weeklyOffInfo.days.map(d => d.slice(0, 3)).join(', ') : 'None configured'}
                                                            </span>
                                                        </div>
                                                    </div>
                                                    {/* 3. Integrated Clean Underline Tab Bar */}
                                                    <div className="px-5 sm:px-7 border-t border-slate-100 bg-slate-50/50 flex items-center gap-1 overflow-x-auto scrollbar-none">
                                                        {TABS.map(tab => {
                                                            const Icon = tab.icon;
                                                            const isActive = activeTab === tab.id;
                                                            return (
                                                                <button
                                                                    key={tab.id}
                                                                    type="button"
                                                                    onClick={() => setActiveTab(tab.id)}
                                                                    className={`relative inline-flex items-center gap-2 px-4 py-3.5 text-xs font-semibold whitespace-nowrap transition-colors ${isActive
                                                                            ? 'text-primary'
                                                                            : 'text-slate-500 hover:text-slate-800'
                                                                        }`}
                                                                >
                                                                    <Icon className={`w-4 h-4 shrink-0 ${isActive ? 'text-primary' : 'text-slate-400'}`} />
                                                                    <span>{tab.label}</span>
                                                                    {tab.count !== undefined && (
                                                                        <span className={`px-1.5 py-0.5 rounded-full text-[10px] font-bold leading-none ${isActive
                                                                                ? 'bg-primary-light text-primary'
                                                                                : 'bg-slate-200/80 text-slate-600'
                                                                            }`}>
                                                                            {tab.count}
                                                                        </span>
                                                                    )}
                                                                    {isActive && (
                                                                        <span
                                                                            className="absolute bottom-0 left-3 right-3 h-0.5 rounded-t-full"
                                                                            style={{ backgroundColor: 'var(--primary-color, #090b4e)' }}
                                                                        />
                                                                    )}
                                                                </button>
                                                            );
                                                        })}
                                                    </div>
                                                </div>

                                                {/* Theme-Aware Segmented Tab Navigation Bar */}
                                                <div className="bg-white rounded-2xl border border-slate-200 shadow-sm p-1.5 flex items-center gap-1.5 overflow-x-auto scrollbar-none">
                                                    {TABS.map(tab => {
                                                        const Icon = tab.icon;
                                                        const isActive = activeTab === tab.id;
                                                        return (
                                                            <button
                                                                key={tab.id}
                                                                type="button"
                                                                onClick={() => setActiveTab(tab.id)}
                                                                className={`inline-flex items-center gap-2 px-4 py-2.5 rounded-xl text-xs font-semibold whitespace-nowrap transition-all ${isActive
                                                                        ? 'bg-primary text-white shadow-sm'
                                                                        : 'text-slate-600 hover:text-slate-900 hover:bg-slate-100/80'
                                                                    }`}
                                                            >
                                                                <Icon className={`w-4 h-4 shrink-0 ${isActive ? 'text-white' : 'text-slate-400'}`} />
                                                                <span>{tab.label}</span>
                                                                {tab.count !== undefined && (
                                                                    <span className={`px-1.5 py-0.5 rounded-full text-[10px] font-bold leading-none ${isActive ? 'bg-white/20 text-white' : 'bg-slate-200/80 text-slate-700'
                                                                        }`}>
                                                                        {tab.count}
                                                                    </span>
                                                                )}
                                                            </button>
                                                        );
                                                    })}
                                                </div>

                                                {/* Pending Salary Modification Notice Banner */}
                                                {pending_salary_modification && (
                                                    <div className="bg-amber-50 border border-amber-200 rounded-2xl p-4 sm:p-5 flex flex-col md:flex-row md:items-center justify-between gap-4 shadow-sm">
                                                        <div className="flex items-start gap-3.5">
                                                            <div className="h-10 w-10 rounded-xl bg-amber-100 text-amber-700 flex items-center justify-center text-lg shrink-0">
                                                                <FiAlertCircle />
                                                            </div>
                                                            <div>
                                                                <div className="flex flex-wrap items-center gap-2">
                                                                    <h4 className="text-sm font-bold text-amber-950">
                                                                        Pending Salary Modification Request
                                                                    </h4>
                                                                    <span className="text-[10px] font-bold uppercase tracking-wider bg-amber-200/70 text-amber-900 px-2 py-0.5 rounded-full">
                                                                        Awaiting HR Approval
                                                                    </span>
                                                                </div>
                                                                <p className="text-xs text-amber-900 mt-1">
                                                                    Proposed Basic Salary: <span className="font-bold tabular-nums">{currency} {Number(pending_salary_modification.proposed_basic_salary || 0).toLocaleString(undefined, { minimumFractionDigits: 2 })}</span> (Current: {currency} {Number(pending_salary_modification.current_basic_salary || 0).toLocaleString(undefined, { minimumFractionDigits: 2 })})
                                                                    {pending_salary_modification.requester?.name && (
                                                                        <span> &bull; Submitted by <span className="font-semibold">{pending_salary_modification.requester.name}</span> ({pending_salary_modification.requester.role || 'User'})</span>
                                                                    )}
                                                                </p>
                                                            </div>
                                                        </div>

                                                        <div className="flex flex-wrap items-center gap-2 self-end md:self-auto shrink-0">
                                                            {can_approve_salary ? (
                                                                <>
                                                                    <button
                                                                        type="button"
                                                                        onClick={() => setSalaryActionModal({ isOpen: true, type: 'reject', notes: '', processing: false })}
                                                                        className="px-3.5 py-2 text-xs font-semibold text-rose-700 bg-white border border-rose-200 hover:bg-rose-50 rounded-xl transition"
                                                                    >
                                                                        Reject
                                                                    </button>
                                                                    <button
                                                                        type="button"
                                                                        onClick={() => setSalaryActionModal({ isOpen: true, type: 'approve', notes: '', processing: false })}
                                                                        className="px-4 py-2 text-xs font-semibold text-white bg-emerald-600 hover:bg-emerald-700 rounded-xl transition shadow-sm"
                                                                    >
                                                                        Approve &amp; Apply
                                                                    </button>
                                                                </>
                                                            ) : (
                                                                <div className="relative group inline-block">
                                                                    <button
                                                                        type="button"
                                                                        disabled
                                                                        className="inline-flex items-center gap-1.5 px-3.5 py-2 text-xs font-semibold text-slate-400 bg-slate-100 border border-slate-200 rounded-xl cursor-not-allowed opacity-75"
                                                                    >
                                                                        <FiLock className="h-3.5 w-3.5 text-slate-400" />
                                                                        <span>Approve &amp; Apply</span>
                                                                    </button>
                                                                    <div className="absolute bottom-full right-0 mb-2 hidden group-hover:flex items-center gap-1.5 z-50 w-64 p-2.5 text-[11px] leading-tight text-white bg-slate-800 rounded-xl shadow-xl pointer-events-none">
                                                                        <FiInfo className="h-4 w-4 text-amber-400 shrink-0" />
                                                                        <span>{approve_disabled_reason || "Approval requires 'Approve Salary Modifications' permission and Branch HR authorization."}</span>
                                                                    </div>
                                                                </div>
                                                            )}
                                                            <Link
                                                                href={route('salary-modifications.index')}
                                                                className="px-3.5 py-2 text-xs font-semibold text-slate-600 bg-white border border-slate-200 hover:bg-slate-50 rounded-xl transition"
                                                            >
                                                                All Requests
                                                            </Link>
                                                        </div>
                                                    </div>
                                                )}

                                                {/* ============================================================== */}
                                                {/* TAB 1: OVERVIEW & PERSONAL DETAILS */}
                                                {/* ============================================================== */}
                                                {activeTab === 'overview' && (
                                                    <div className="grid grid-cols-1 lg:grid-cols-12 gap-5">

                                                        {/* 1. Personal & Demographic Card */}
                                                        {/* 1. Personal & Demographic Card (Clean Definition Spec Layout) */}
                                                        <div className="lg:col-span-8 bg-white rounded-2xl p-6 border border-slate-200 shadow-sm space-y-5">
                                                            <div className="flex items-center justify-between pb-4 border-b border-slate-100">
                                                                <div className="flex items-center gap-3">
                                                                    <div className="p-2.5 bg-primary-light text-primary rounded-xl">
                                                                        <FiUser className="w-5 h-5" />
                                                                    </div>
                                                                    <div>
                                                                        <h3 className="text-base font-bold text-slate-900">Personal &amp; Legal Identity</h3>
                                                                        <p className="text-xs text-slate-500">Demographic details and government-issued IDs</p>
                                                                        <p className="text-xs text-slate-500">Demographic profile and government identification records</p>
                                                                    </div>
                                                                </div>
                                                                <span className="text-xs font-semibold text-primary bg-primary-light px-3 py-1 rounded-full">
                                                                    {employee.gender || 'Employee'}
                                                                </span>
                                                                {employee.gender && (
                                                                    <span className="text-xs font-semibold text-primary bg-primary-light px-3 py-1 rounded-full capitalize">
                                                                        {employee.gender}
                                                                    </span>
                                                                )}
                                                            </div>

                                                            <div className="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 gap-3.5">
                                                                <InfoField label="Full Legal Name" value={employee.name} icon={<FiUser />} />
                                                                <InfoField label="Employee Code" value={employee.employee_code} icon={<FiShield />} isMono />
                                                                <InfoField label="Gender" value={employee.gender} icon={<FiUser />} />
                                                                <InfoField label="Date of Birth" value={formatDate(employee.dob)} icon={<FiCalendar />} />
                                                                <InfoField label="Nationality" value={employee.nationality} icon={<FiGlobe />} />
                                                                <InfoField label="Marital Status" value={employee.marital_status} icon={<FiUser />} />
                                                                <div className="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 gap-x-6 gap-y-5">
                                                                    <SpecItem label="Full Legal Name" value={employee.name} />
                                                                    <SpecItem
                                                                        label="Employee Code"
                                                                        value={employee.employee_code}
                                                                        isMono
                                                                        copyKey="spec_code"
                                                                    />
                                                                    <SpecItem label="Gender" value={employee.gender} />
                                                                    <SpecItem label="Date of Birth" value={formatDate(employee.dob)} />
                                                                    <SpecItem label="Nationality" value={employee.nationality} />
                                                                    <SpecItem label="Marital Status" value={employee.marital_status} />

                                                                    {(isIndiaMode || isAllMode) && (
                                                                        <>
                                                                            <InfoField label="Aadhar Card No." value={employee.aadhar_number} icon={<FiCreditCard />} isMono />
                                                                            <InfoField label="PAN Card No." value={employee.pan_number} icon={<FiCreditCard />} isMono />
                                                                            <SpecItem label="Aadhar Card No." value={employee.aadhar_number} isMono copyKey="spec_aadhar" />
                                                                            <SpecItem label="PAN Card No." value={employee.pan_number} isMono copyKey="spec_pan" />
                                                                        </>
                                                                    )}

                                                                    {(isQatarMode || isAllMode) && (
                                                                        <>
                                                                            <InfoField label="Qatar ID (QID)" value={employee.qid_number} icon={<FiCreditCard />} isMono />
                                                                            <InfoField label="QID Expiry Date" value={formatDate(employee.qid_expiry_date)} icon={<FiCalendar />} />
                                                                            <InfoField label="Passport Number" value={employee.passport_number} icon={<FiGlobe />} isMono />
                                                                            <InfoField label="Passport Expiry" value={formatDate(employee.passport_expiry_date)} icon={<FiCalendar />} />
                                                                            <InfoField label="Health Card No." value={employee.health_card_number} icon={<FiShield />} isMono />
                                                                            <InfoField label="Health Card Expiry" value={formatDate(employee.health_card_expiry_date)} icon={<FiCalendar />} />
                                                                            <InfoField label="Sponsor / Kafeel" value={employee.sponsor} icon={<FiShield />} />
                                                                            <SpecItem label="Qatar ID (QID)" value={employee.qid_number} isMono copyKey="spec_qid" />
                                                                            <SpecItem label="QID Expiry Date" value={formatDate(employee.qid_expiry_date)} expiryDate={employee.qid_expiry_date} />
                                                                            <SpecItem label="Passport Number" value={employee.passport_number} isMono copyKey="spec_passport" />
                                                                            <SpecItem label="Passport Expiry" value={formatDate(employee.passport_expiry_date)} expiryDate={employee.passport_expiry_date} />
                                                                            <SpecItem label="Health Card No." value={employee.health_card_number} isMono copyKey="spec_health" />
                                                                            <SpecItem label="Health Card Expiry" value={formatDate(employee.health_card_expiry_date)} expiryDate={employee.health_card_expiry_date} />
                                                                            <SpecItem label="Sponsor / Kafeel" value={employee.sponsor} />
                                                                        </>
                                                                    )}
                                                                </div>
                                                            </div>

                                                            {/* 2. Contact Channels & Snapshot Card */}
                                                            {/* 2. Contact Channels & Employment Snapshot Card */}
                                                            <div className="lg:col-span-4 bg-white rounded-2xl p-6 border border-slate-200 shadow-sm flex flex-col justify-between space-y-5">
                                                                <div>
                                                                    <div className="flex items-center gap-3 pb-4 border-b border-slate-100">
                                                                        <div className="p-2.5 bg-emerald-50 text-emerald-600 rounded-xl">
                                                                            <FiPhone className="w-5 h-5" />
                                                                        </div>
                                                                        <div>
                                                                            <h3 className="text-base font-bold text-slate-900">Contact Channels</h3>
                                                                            <p className="text-xs text-slate-500">Official and personal reachability</p>
                                                                            <h3 className="text-base font-bold text-slate-900">Contact &amp; Reachability</h3>
                                                                            <p className="text-xs text-slate-500">Direct communication channels</p>
                                                                        </div>
                                                                    </div>

                                                                    <div className="space-y-3 mt-5">
                                                                        <div className="p-3.5 bg-slate-50/80 hover:bg-slate-100/80 transition-colors rounded-xl border border-slate-200/80 flex items-center justify-between gap-2">
                                                                            <div className="divide-y divide-slate-100 mt-2">
                                                                                <div className="py-3.5 flex items-center justify-between gap-2">
                                                                                    <div className="flex items-center gap-3 min-w-0">
                                                                                        <div className="p-2 bg-white text-emerald-600 rounded-lg border border-slate-200/70 shrink-0">
                                                                                            <div className="w-9 h-9 rounded-xl bg-emerald-50 text-emerald-600 flex items-center justify-center shrink-0">
                                                                                                <FiPhone className="w-4 h-4" />
                                                                                            </div>
                                                                                            <div className="min-w-0">
                                                                                                <span className="text-[10px] font-semibold text-slate-400 uppercase tracking-wider block">Mobile Number</span>
                                                                                                <p className="text-sm font-semibold text-slate-900 truncate">{employee.mobile || '-'}</p>
                                                                                                <span className="text-[11px] font-medium text-slate-400 block">Mobile Number</span>
                                                                                                <p className="text-xs font-semibold text-slate-900 truncate">{employee.mobile || 'Not provided'}</p>
                                                                                            </div>
                                                                                        </div>
                                                                                        {employee.mobile && (
                                            <a href={`tel:${employee.mobile}`} className="text-xs font-semibold text-emerald-700 px-2.5 py-1 bg-emerald-50 hover:bg-emerald-100 rounded-lg transition-colors shrink-0">
                                                Call
                                            </a>
                                            <div className="flex items-center gap-1 shrink-0">
                                                <button
                                                    type="button"
                                                    onClick={() => handleCopy('mobile', employee.mobile)}
                                                    className="p-1.5 text-slate-400 hover:text-slate-700 hover:bg-slate-100 rounded-lg transition-colors"
                                                    title="Copy phone number"
                                                >
                                                    {copiedKey === 'mobile' ? <FiCheck className="w-3.5 h-3.5 text-emerald-600" /> : <FiCopy className="w-3.5 h-3.5" />}
                                                </button>
                                                <a
                                                    href={`tel:${employee.mobile}`}
                                                    className="text-xs font-semibold text-emerald-700 px-2.5 py-1 bg-emerald-50 hover:bg-emerald-100 rounded-lg transition-colors"
                                                >
                                                    Call
                                                </a>
                                            </div>
                                                                                        )}
                                                                                    </div>

                                                                                    <div className="p-3.5 bg-slate-50/80 hover:bg-slate-100/80 transition-colors rounded-xl border border-slate-200/80 flex items-center justify-between gap-2">
                                                                                        <div className="py-3.5 flex items-center justify-between gap-2">
                                                                                            <div className="flex items-center gap-3 min-w-0">
                                                                                                <div className="p-2 bg-white text-primary rounded-lg border border-slate-200/70 shrink-0">
                                                                                                    <div className="w-9 h-9 rounded-xl bg-primary-light text-primary flex items-center justify-center shrink-0">
                                                                                                        <FiMail className="w-4 h-4" />
                                                                                                    </div>
                                                                                                    <div className="min-w-0">
                                                                                                        <span className="text-[10px] font-semibold text-slate-400 uppercase tracking-wider block">Email Address</span>
                                                                                                        <p className="text-sm font-semibold text-slate-900 truncate" title={employee.email}>{employee.email || '-'}</p>
                                                                                                        <span className="text-[11px] font-medium text-slate-400 block">Email Address</span>
                                                                                                        <p className="text-xs font-semibold text-slate-900 truncate" title={employee.email}>{employee.email || 'Not provided'}</p>
                                                                                                    </div>
                                                                                                </div>
                                                                                                {employee.email && (
                                            <a href={`mailto:${employee.email}`} className="text-xs font-semibold text-primary px-2.5 py-1 bg-primary-light hover:opacity-85 rounded-lg transition-all shrink-0">
                                                Email
                                            </a>
                                            <div className="flex items-center gap-1 shrink-0">
                                                <button
                                                    type="button"
                                                    onClick={() => handleCopy('email', employee.email)}
                                                    className="p-1.5 text-slate-400 hover:text-slate-700 hover:bg-slate-100 rounded-lg transition-colors"
                                                    title="Copy email address"
                                                >
                                                    {copiedKey === 'email' ? <FiCheck className="w-3.5 h-3.5 text-emerald-600" /> : <FiCopy className="w-3.5 h-3.5" />}
                                                </button>
                                                <a
                                                    href={`mailto:${employee.email}`}
                                                    className="text-xs font-semibold text-primary px-2.5 py-1 bg-primary-light hover:opacity-85 rounded-lg transition-all"
                                                >
                                                    Email
                                                </a>
                                            </div>
                                                                                                )}
                                                                                            </div>

                                                                                            <div className="p-3.5 bg-slate-50/80 hover:bg-slate-100/80 transition-colors rounded-xl border border-slate-200/80 flex items-center gap-3">
                                                                                                <div className="p-2 bg-white text-primary rounded-lg border border-slate-200/70 shrink-0">
                                                                                                    <div className="py-3.5 flex items-center gap-3">
                                                                                                        <div className="w-9 h-9 rounded-xl bg-slate-100 text-slate-600 flex items-center justify-center shrink-0">
                                                                                                            <FiMapPin className="w-4 h-4" />
                                                                                                        </div>
                                                                                                        <div className="min-w-0">
                                                                                                            <span className="text-[10px] font-semibold text-slate-400 uppercase tracking-wider block">Residential Location</span>
                                                                                                            <p className="text-sm font-semibold text-slate-900 truncate capitalize">{employee.location || '-'}</p>
                                                                                                            <span className="text-[11px] font-medium text-slate-400 block">Residential Location</span>
                                                                                                            <p className="text-xs font-semibold text-slate-900 truncate capitalize">{employee.location || 'Not provided'}</p>
                                                                                                        </div>
                                                                                                    </div>
                                                                                                </div>
                                                                                            </div>

                                                                                            <div className="pt-4 border-t border-slate-100 space-y-2 text-xs">
                                                                                                <div className="p-3.5 bg-slate-50 rounded-xl border border-slate-200/80 space-y-2 text-xs">
                                                                                                    <div className="flex items-center justify-between gap-2">
                                                                                                        <span className="text-slate-500">Primary Work Branch</span>
                                                                                                        <span className="font-semibold text-slate-900 truncate max-w-[180px]">
                                                                                                            {assignedCompanies.length > 0 ? assignedCompanies[0].name : (employee.company?.name || 'Main Branch')}
                                                                                                        </span>
                                                                                                        <span className="text-slate-500">Reporting Manager</span>
                                                                                                        <span className="font-semibold text-slate-900 truncate max-w-[170px]">{employee.reported_to || 'Not assigned'}</span>
                                                                                                    </div>
                                                                                                    <div className="flex items-center justify-between gap-2">
                                                                                                        <span className="text-slate-500">Joined Date</span>
                                                                                                        <span className="font-semibold text-slate-900">{formatDate(employee.joined_date) || '-'}</span>
                                                                                                        <span className="text-slate-500">Assigned Shift</span>
                                                                                                        <span className="font-semibold text-slate-900 truncate max-w-[170px]">{employee.shift || 'Standard'}</span>
                                                                                                    </div>
                                                                                                    <div className="flex items-center justify-between gap-2">
                                                                                                        <span className="text-slate-500">End / Expiry Date</span>
                                                                                                        <span className="font-semibold text-slate-900">
                                                                                                            {periodEndDate ? formatDate(periodEndDate) : (categoryLower.includes('permanent') ? 'No Expiry' : '-')}
                                                                                                        </span>
                                                                                                    </div>
                                                                                                </div>
                                                                                            </div>

                                                                                            {/* 3. Leave Allocation & Balances */}
                                                                                            {(() => {
                                                                                                const allBalances = activeLeaveBalances || [];
                                                                                                const filteredBalances = allBalances.filter(item => {
                                                                                                    if (!leaveTypeFilter.trim()) return true;
                                                                                                    const name = (item?.leave_type?.name || item?.leave_type_name || item?.name || '').toLowerCase();
                                                                                                    return name.includes(leaveTypeFilter.toLowerCase().trim());
                                                                                                });
                                                                                                const hasMoreThanFive = filteredBalances.length > 5;
                                                                                                const itemsToShow = (showAllLeaveCards || leaveTypeFilter.trim()) ? filteredBalances : filteredBalances.slice(0, 5);
                                                                                                const totalRemaining = allBalances.reduce((acc, item) => {
                                                                                                    const total = Number(item.total_days || 0) + Number(item.carry_forward_days || 0);
                                                                                                    return acc + Number(item.remaining_days ?? total);
                                                                                                }, 0);

                                                                                                return (
                                                                                                    <div className="lg:col-span-12 bg-white rounded-2xl p-6 border border-slate-200 shadow-sm space-y-5">
                                                                                                        <div className="flex flex-wrap items-center justify-between gap-3 pb-4 border-b border-slate-100">
                                                                                                            <div className="flex items-center gap-3">
                                                                                                                <div className="p-2.5 bg-primary-light text-primary rounded-xl shrink-0">
                                                                                                                    <FiCalendar className="w-5 h-5" />
                                                                                                                </div>
                                                                                                                <div>
                                                                                                                    <div className="flex flex-wrap items-center gap-2">
                                                                                                                        <h3 className="text-base font-bold text-slate-900">
                                                                                                                            Leave Allocation &amp; Balances ({new Date().getFullYear()})
                                                                                                                        </h3>
                                                                                                                        <span className="text-[11px] font-semibold px-2.5 py-0.5 rounded-full bg-emerald-50 text-emerald-700 border border-emerald-200 tabular-nums">
                                                                                                                            {totalRemaining}d Total Left
                                                                                                                            {totalRemaining}d Remaining
                                                                                                                        </span>
                                                                                                                        <span className="text-xs text-slate-400">
                                                                                                                            ({allBalances.length} {allBalances.length === 1 ? 'Type' : 'Types'})
                                                                                                                        </span>
                                                                                                                    </div>
                                                                                                                    <p className="text-xs text-slate-500 mt-0.5">
                                                                                                                        Annual leave quotas, carried forward days, taken, and remaining balances
                                                                                                                        Annual leave quotas, carried forward days, used days, and available balance
                                                                                                                    </p>
                                                                                                                </div>
                                                                                                            </div>

                                                                                                            <div className="flex flex-wrap items-center gap-2">
                                                                                                                {allBalances.length > 5 && (
                                                <input
                                                    type="text"
                                                    placeholder="Filter leave type..."
                                                    value={leaveTypeFilter}
                                                    onChange={(e) => setLeaveTypeFilter(e.target.value)}
                                                    className="w-36 sm:w-44 px-3 py-1.5 text-xs bg-slate-50 border border-slate-200 rounded-lg outline-none focus:bg-white focus:border-primary focus:ring-1 focus:ring-primary/20"
                                                />
                                                <div className="relative">
                                                    <FiSearch className="w-3.5 h-3.5 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none" />
                                                    <input
                                                        type="text"
                                                        placeholder="Filter leave type..."
                                                        value={leaveTypeFilter}
                                                        onChange={(e) => setLeaveTypeFilter(e.target.value)}
                                                        className="w-40 sm:w-48 pl-8 pr-3 py-1.5 text-xs bg-slate-50 border border-slate-200 rounded-xl outline-none focus:bg-white focus:border-primary focus:ring-1 focus:ring-primary/20"
                                                    />
                                                </div>
                                                                                                                )}

                                                                                                                {hasMoreThanFive && !leaveTypeFilter.trim() && (
                                                                                                                    <button
                                                                                                                        type="button"
                                                                                                                        onClick={() => setShowAllLeaveCards(!showAllLeaveCards)}
                                                                                                                        className="text-xs font-semibold text-primary px-3 py-1.5 rounded-lg bg-primary-light hover:opacity-85 transition-all"
                                                                                                                        className="text-xs font-semibold text-primary px-3 py-1.5 rounded-xl bg-primary-light hover:opacity-85 transition-all"
                                                                                                                    >
                                                                                                                        {showAllLeaveCards ? 'Show Less' : `Show All (${allBalances.length})`}
                                                                                                                    </button>
                                                                                                                )}

                                                                                                                <Link
                                                                                                                    href={route('leave-requests.index')}
                                                                                                                    className="text-xs font-semibold text-slate-700 hover:text-slate-900 inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-slate-100 hover:bg-slate-200 transition-colors"
                                                                                                                    className="text-xs font-semibold text-slate-700 hover:text-slate-900 inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl bg-slate-100 hover:bg-slate-200 transition-colors"
                                                                                                                >
                                                                                                                    <span>Leave History</span>
                                                                                                                    <span>&rarr;</span>
                                                                                                                </Link>
                                                                                                            </div>
                                                                                                        </div>

                                                                                                        {itemsToShow && itemsToShow.length > 0 ? (
                                                                                                            <div className="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-5 gap-4">
                                                                                                                {itemsToShow.map((bal, idx) => {
                                                                                                                    const total = Number(bal.total_days || 0) + Number(bal.carry_forward_days || 0);
                                                                                                                    const carry = Number(bal.carry_forward_days || 0);
                                                                                                                    const total = Number(bal.total_days || 0) + carry;
                                                                                                                    const remaining = Number(bal.remaining_days ?? total);
                                                                                                                    const used = Number(bal.used_days || 0);
                                                                                                                    const leaveName = bal.leave_type?.name || bal.leave_type_name || 'Leave';
                                                                                                                    const pct = total > 0 ? Math.min(100, Math.max(0, Math.round((remaining / total) * 100))) : 0;
                                                                                                                    const barColor = pct <= 20 ? 'bg-rose-500' : pct <= 50 ? 'bg-amber-500' : 'bg-emerald-500';

                                                                                                                    return (
                                                                                                                        <div
                                                                                                                            key={bal.id || idx}
                                                                                                                            className="p-4 rounded-xl border border-slate-200 bg-white hover:border-primary/40 shadow-sm transition-all flex flex-col justify-between"
                                                                                                                            className="p-4 rounded-xl border border-slate-200 bg-slate-50/40 hover:bg-white hover:border-primary/40 shadow-sm transition-all flex flex-col justify-between"
                                                                                                                        >
                                                                                                                            <div>
                                                                                                                                <div className="flex items-center justify-between gap-1.5 mb-2">
                                                                                                                                    <span className="text-[11px] font-bold uppercase tracking-wider text-slate-700 truncate" title={leaveName}>
                                                                                                                                        {leaveName}
                                                                                                                                    </span>
                                                                                                                                    <span className={`w-2 h-2 rounded-full shrink-0 ${pct <= 20 ? 'bg-rose-500' : pct <= 50 ? 'bg-amber-500' : 'bg-emerald-500'}`} />
                                                                                                                                    <span className={`w-2 h-2 rounded-full shrink-0 ${barColor}`} />
                                                                                                                                </div>
                                                                                                                                <div className="flex items-baseline gap-1 mt-1 tabular-nums">
                                                                                                                                    <span className="text-2xl font-bold text-slate-900">{remaining}</span>
                                                                                                                                    <span className="text-xs font-medium text-slate-400">/ {total}d left</span>
                                                                                                                                </div>
                                                                                                                                <div className="w-full bg-slate-100 rounded-full h-1.5 mt-3 overflow-hidden">
                                                                                                                                    <div className="w-full bg-slate-200/70 rounded-full h-1.5 mt-3 overflow-hidden">
                                                                                                                                        <div
                                                                                                                                            className="bg-emerald-500 h-1.5 rounded-full transition-all duration-500"
                                                                                                                                            className={`${barColor} h-1.5 rounded-full transition-all duration-500`}
                                                                                                                                            style={{ width: `${pct}%` }}
                                                                                                                                        />
                                                                                                                                    </div>
                                                                                                                                </div>
                                                                                                                                <div className="flex items-center justify-between text-[11px] text-slate-500 mt-4 pt-2.5 border-t border-slate-100 tabular-nums">
                                                                                                                                    <div className="flex items-center justify-between text-[11px] text-slate-500 mt-4 pt-2.5 border-t border-slate-200/70 tabular-nums">
                                                                                                                                        <span>Used: <strong className="text-rose-600 font-semibold">{used}d</strong></span>
                                                                                                                                        <span>Quota: <strong className="text-slate-800 font-semibold">{total}d</strong></span>
                                                                                                                                        <span>
                                                                                                                                            Quota: <strong className="text-slate-800 font-semibold">{total}d</strong>
                                                                                                                                            {carry > 0 && <span className="text-slate-400"> (+{carry})</span>}
                                                                                                                                        </span>
                                                                                                                                    </div>
                                                                                                                                </div>
                                                                                                                                );
                                            })}
                                                                                                                            </div>
                                                                                                                            ) : (
                                                                                                                            <div className="p-8 text-center bg-slate-50 rounded-xl border border-dashed border-slate-200">
                                                                                                                                <p className="text-xs text-slate-500">
                                                                                                                                    {leaveTypeFilter ? `No leave types matching "${leaveTypeFilter}".` : `No leave quota balances allocated for this employee for ${new Date().getFullYear()}.`}
                                                                                                                                </p>
                                                                                                                            </div>
                                    )}
                                                                                                                        </div>
                                                                                                                    );
                                                                                                                })()}

                                                                                                            </div>
                                                                                                        )}

                                                                                                        {/* ============================================================== */}
                                                                                                        {/* TAB 2: WORK & PLACEMENT */}
                                                                                                        {/* ============================================================== */}
                                                                                                        {activeTab === 'work' && (
                                                                                                            <div className="bg-white rounded-2xl p-6 border border-slate-200 shadow-sm space-y-6">
                                                                                                                <div className="flex items-center gap-3 pb-4 border-b border-slate-100">
                                                                                                                    <div className="p-2.5 bg-primary-light text-primary rounded-xl">
                                                                                                                        <FiBriefcase className="w-5 h-5" />
                                                                                                                    </div>
                                                                                                                    <div>
                                                                                                                        <h3 className="text-base font-bold text-slate-900">Work Placement &amp; System Access</h3>
                                                                                                                        <p className="text-xs text-slate-500">Assigned branches, departments, designation, and reporting manager</p>
                                                                                                                    </div>
                                                                                                                </div>

                                                                                                                <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                                                                                                                    <div className="p-4 bg-slate-50/80 rounded-xl border border-slate-200">
                                                                                                                        <div className="flex items-center justify-between mb-3">
                                                                                                                            <span className="text-xs font-semibold text-slate-700 uppercase tracking-wider flex items-center gap-1.5">
                                                                                                                                <FiBriefcase className="w-3.5 h-3.5 text-primary" />
                                                                                                                                <span>Assigned Branches / Companies</span>
                                                                                                                                <div className="space-y-5">
                                                                                                                                    <div className="bg-white rounded-2xl p-6 border border-slate-200 shadow-sm space-y-6">
                                                                                                                                        <div className="flex items-center justify-between pb-4 border-b border-slate-100">
                                                                                                                                            <div className="flex items-center gap-3">
                                                                                                                                                <div className="p-2.5 bg-primary-light text-primary rounded-xl">
                                                                                                                                                    <FiBriefcase className="w-5 h-5" />
                                                                                                                                                </div>
                                                                                                                                                <div>
                                                                                                                                                    <h3 className="text-base font-bold text-slate-900">Work Placement &amp; Organization</h3>
                                                                                                                                                    <p className="text-xs text-slate-500">Assigned branches, departments, role, supervisor, and tenure details</p>
                                                                                                                                                </div>
                                                                                                                                            </div>
                                                                                                                                            {employee.role_name && (
                                    <span className="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-xs font-semibold bg-primary-light text-primary">
                                        <FiShield className="w-3.5 h-3.5" />
                                        <span>{employee.role_name}</span>
                                    </span>
                                    <span className="px-2.5 py-0.5 rounded-full text-[11px] font-semibold bg-primary-light text-primary">
                                        {assignedCompanies.length} {assignedCompanies.length === 1 ? 'Branch' : 'Branches'}
                                    </span>
                                </div>
                                                                                                                                        {assignedCompanies.length > 0 ? (
                                                                                                                                            <div className="flex flex-wrap gap-2">
                                                                                                                                                {assignedCompanies.map((c, i) => (
                                                                                                                                                    <span
                                                                                                                                                        key={c.id || i}
                                                                                                                                                        className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-semibold bg-white border border-slate-200 text-slate-800 shadow-sm"
                                                                                                                                                    >
                                                                                                                                                        <span className="w-2 h-2 rounded-full bg-primary" />
                                                                                                                                                        <span>{c.name}</span>
                                                                                                                                                    </span>
                                                                                                                                                ))}
                                                                                                                                            </div>
                                                                                                                                        ) : (
                                                                                                                                            <p className="text-xs text-slate-400 italic">No branch assigned</p>
                                                                                                                                        )}
                                                                                                                                    </div>

                                                                                                                                    <div className="p-4 bg-slate-50/80 rounded-xl border border-slate-200">
                                                                                                                                        <div className="flex items-center justify-between mb-3">
                                                                                                                                            <span className="text-xs font-semibold text-slate-700 uppercase tracking-wider flex items-center gap-1.5">
                                                                                                                                                <FiLayers className="w-3.5 h-3.5 text-primary" />
                                                                                                                                                <span>Assigned Departments</span>
                                                                                                                                            </span>
                                                                                                                                            <span className="px-2.5 py-0.5 rounded-full text-[11px] font-semibold bg-primary-light text-primary">
                                                                                                                                                {assignedDepartments.length} {assignedDepartments.length === 1 ? 'Department' : 'Departments'}
                                                                                                                                            </span>
                                                                                                                                            <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                                                                                                                                                <div className="p-4 bg-slate-50/70 rounded-xl border border-slate-200">
                                                                                                                                                    <div className="flex items-center justify-between mb-3">
                                                                                                                                                        <span className="text-xs font-semibold text-slate-700 uppercase tracking-wider flex items-center gap-1.5">
                                                                                                                                                            <FiBriefcase className="w-3.5 h-3.5 text-primary" />
                                                                                                                                                            <span>Assigned Branches / Companies</span>
                                                                                                                                                        </span>
                                                                                                                                                        <span className="px-2.5 py-0.5 rounded-full text-[11px] font-semibold bg-primary-light text-primary">
                                                                                                                                                            {assignedCompanies.length} {assignedCompanies.length === 1 ? 'Branch' : 'Branches'}
                                                                                                                                                        </span>
                                                                                                                                                    </div>
                                                                                                                                                    {assignedCompanies.length > 0 ? (
                                                                                                                                                        <div className="flex flex-wrap gap-2">
                                                                                                                                                            {assignedCompanies.map((c, i) => (
                                                                                                                                                                <span
                                                                                                                                                                    key={c.id || i}
                                                                                                                                                                    className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-semibold bg-white border border-slate-200 text-slate-800 shadow-sm"
                                                                                                                                                                >
                                                                                                                                                                    <span className="w-2 h-2 rounded-full bg-primary" />
                                                                                                                                                                    <span>{c.name}</span>
                                                                                                                                                                </span>
                                                                                                                                                            ))}
                                                                                                                                                        </div>
                                                                                                                                                    ) : (
                                                                                                                                                        <p className="text-xs text-slate-400 italic">No branch assigned</p>
                                                                                                                                                    )}
                                                                                                                                                </div>
                                                                                                                                                {assignedDepartments.length > 0 ? (
                                    <div className="flex flex-wrap gap-2">
                                        {assignedDepartments.map((d, i) => (
                                            <span
                                                key={d.id || i}
                                                className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-semibold bg-white border border-slate-200 text-slate-800 shadow-sm"
                                            >
                                                <span className="w-2 h-2 rounded-full bg-secondary" />
                                                <span>{d.name}</span>
                                            </span>
                                        ))}

                                <div className="p-4 bg-slate-50/70 rounded-xl border border-slate-200">
                                    <div className="flex items-center justify-between mb-3">
                                        <span className="text-xs font-semibold text-slate-700 uppercase tracking-wider flex items-center gap-1.5">
                                            <FiLayers className="w-3.5 h-3.5 text-primary" />
                                            <span>Assigned Departments</span>
                                        </span>
                                        <span className="px-2.5 py-0.5 rounded-full text-[11px] font-semibold bg-primary-light text-primary">
                                            {assignedDepartments.length} {assignedDepartments.length === 1 ? 'Department' : 'Departments'}
                                        </span>
                                    </div>
                                ) : (
                                    <p className="text-xs text-slate-400 italic">No department assigned</p>
                                )}
                                    {assignedDepartments.length > 0 ? (
                                        <div className="flex flex-wrap gap-2">
                                            {assignedDepartments.map((d, i) => (
                                                <span
                                                    key={d.id || i}
                                                    className="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-semibold bg-white border border-slate-200 text-slate-800 shadow-sm"
                                                >
                                                    <span className="w-2 h-2 rounded-full bg-secondary" />
                                                    <span>{d.name}</span>
                                                </span>
                                            ))}
                                        </div>
                                    ) : (
                                        <p className="text-xs text-slate-400 italic">No department assigned</p>
                                    )}
                                </div>
                            </div>

                            <div className="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 lg:grid-cols-4 gap-x-6 gap-y-5 pt-2">
                                <SpecItem label="Primary Branch" value={employee.company?.name || employee.company_name || assignedCompanies[0]?.name} />
                                <SpecItem label="Primary Department" value={employee.department?.name || employee.department_name || assignedDepartments[0]?.name} />
                                <SpecItem label="Designation" value={employee.designation} />
                                <SpecItem label="Reporting Supervisor" value={employee.reported_to} />
                                <SpecItem label="System Access Role" value={employee.role_name || 'Employee'} />
                                <SpecItem label="Staff Category" value={employee.employee_category} />
                                <SpecItem label="Assigned Shift" value={employee.shift} />
                                <SpecItem label="Joined Date" value={formatDate(employee.joined_date)} />
                                <SpecItem label="Rejoined Date" value={formatDate(employee.rejoined_date)} />
                                <SpecItem label="Visa Type" value={employee.visa_type} />
                                <SpecItem label="Visa Designation" value={employee.visa_designation} />
                                <SpecItem label="Contract Duration" value={employee.contract_duration} />
                            </div>
                        </div>

                                                                                                                                            <div className="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 lg:grid-cols-4 gap-3.5">
                                                                                                                                                <InfoField label="Primary Branch" value={employee.company?.name || employee.company_name || assignedCompanies[0]?.name} icon={<FiBriefcase />} />
                                                                                                                                                <InfoField label="Primary Department" value={employee.department?.name || employee.department_name || assignedDepartments[0]?.name} icon={<FiLayers />} />
                                                                                                                                                <InfoField label="Designation" value={employee.designation} icon={<FiBriefcase />} />
                                                                                                                                                <InfoField label="Reporting Supervisor" value={employee.reported_to} icon={<FiUser />} />
                                                                                                                                                <InfoField label="System Access Role" value={employee.role_name || 'Employee'} icon={<FiShield />} />
                                                                                                                                                <InfoField label="Joined Date" value={formatDate(employee.joined_date)} icon={<FiCalendar />} />
                                                                                                                                                <InfoField label="Rejoined Date" value={formatDate(employee.rejoined_date)} icon={<FiCalendar />} />
                                                                                                                                                <InfoField label="Staff Category" value={employee.employee_category} icon={<FiLayers />} />
                                                                                                                                                <InfoField label="Assigned Shift" value={employee.shift} icon={<FiClock />} />
                                                                                                                                                <InfoField label="Visa Type" value={employee.visa_type} icon={<FiFileText />} />
                                                                                                                                                <InfoField label="Visa Designation" value={employee.visa_designation} icon={<FiFileText />} />
                                                                                                                                                <InfoField label="Contract Duration" value={employee.contract_duration} icon={<FiClock />} />
                                                                                                                                                <InfoField label="Exit Status" value={employee.exit_status} icon={<FiUser />} />
                                                                                                                                                <InfoField label="Exit Date" value={formatDate(employee.exit_date)} icon={<FiCalendar />} />
                                                                                                                                                <InfoField label="Exit Reason" value={employee.exit_reason} icon={<FiFileText />} />
                                                                                                                                            </div>
                                                                                                                                            {hasExitDetails && (
                                                                                                                                                <div className="bg-white rounded-2xl p-6 border border-rose-200/80 shadow-sm space-y-4">
                                                                                                                                                    <div className="flex items-center gap-3 pb-3 border-b border-rose-100">
                                                                                                                                                        <div className="p-2 bg-rose-50 text-rose-600 rounded-xl">
                                                                                                                                                            <FiAlertCircle className="w-4 h-4" />
                                                                                                                                                        </div>
                                                                                                                                                        <div>
                                                                                                                                                            <h4 className="text-sm font-bold text-slate-900">Offboarding / Exit Record</h4>
                                                                                                                                                            <p className="text-xs text-slate-500">Recorded separation details and exit reason</p>
                                                                                                                                                        </div>
                                                                                                                                                    </div>
                                                                                                                                                    <div className="grid grid-cols-1 sm:grid-cols-3 gap-x-6 gap-y-4">
                                                                                                                                                        <SpecItem label="Exit Status" value={employee.exit_status} />
                                                                                                                                                        <SpecItem label="Exit Date" value={formatDate(employee.exit_date)} />
                                                                                                                                                        <SpecItem label="Exit Reason" value={employee.exit_reason} />
                                                                                                                                                    </div>
                                                                                                                                                </div>
                                                                                                                                            )}
                                                                                                                                        </div>
                )}

                                                                                                                                        {/* ============================================================== */}
                                                                                                                                        {/* TAB 3: SALARY & BANKING */}
                                                                                                                                        {/* ============================================================== */}
                                                                                                                                        {canViewSalary && activeTab === 'salary' && (
                                                                                                                                            <div className="space-y-5">

                                                                                                                                                {pending_salary_modification && (
                                                                                                                                                    <div className="p-5 bg-amber-50 border border-amber-200 rounded-2xl space-y-3 shadow-sm">
                                                                                                                                                        <div className="flex items-center justify-between gap-2">
                                                                                                                                                            <div className="flex items-center gap-2">
                                                                                                                                                                <FiAlertCircle className="text-amber-600 text-lg shrink-0" />
                                                                                                                                                                <h4 className="text-sm font-bold text-slate-900">Pending Salary Revision Request</h4>
                                                                                                                                                            </div>
                                                                                                                                                            <span className="text-[11px] font-semibold px-2.5 py-0.5 rounded-full bg-amber-100 text-amber-800 border border-amber-200">
                                                                                                                                                                Pending HR Review
                                                                                                                                                            </span>
                                                                                                                                                        </div>
                                                                                                                                                        <div className="grid grid-cols-1 sm:grid-cols-3 gap-3 text-xs bg-white p-3.5 rounded-xl border border-amber-100 tabular-nums">
                                                                                                                                                            <div>
                                                                                                                                                                <span className="text-slate-400 block font-medium">Current Basic</span>
                                                                                                                                                                <span className="font-bold text-slate-700 text-sm">{currency} {Number(pending_salary_modification.current_basic_salary || 0).toLocaleString()}</span>
                                                                                                                                                            </div>
                                                                                                                                                            <div>
                                                                                                                                                                <span className="text-primary block font-medium">Proposed Basic</span>
                                                                                                                                                                <span className="font-bold text-slate-900 text-sm">{currency} {Number(pending_salary_modification.proposed_basic_salary || 0).toLocaleString()}</span>
                                                                                                                                                            </div>
                                                                                                                                                            <div>
                                                                                                                                                                <span className="text-slate-400 block font-medium">Adjustment</span>
                                                                                                                                                                <span className="font-bold text-emerald-600 text-sm">
                                                                                                                                                                    +{currency} {(Number(pending_salary_modification.proposed_basic_salary || 0) - Number(pending_salary_modification.current_basic_salary || 0)).toLocaleString()}
                                                                                                                                                                </span>
                                                                                                                                                            </div>
                                                                                                                                                        </div>
                                                                                                                                                        {pending_salary_modification.reason && (
                                                                                                                                                            <p className="text-xs text-slate-600 italic">
                                                                                                                                                                Reason / Notes: &quot;{pending_salary_modification.reason}&quot;
                                                                                                                                                            </p>
                                                                                                                                                        )}
                                                                                                                                                    </div>
                                                                                                                                                )}

                                                                                                                                                <div className="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-4 tabular-nums">
                                                                                                                                                    <div className="p-5 bg-white rounded-2xl border border-slate-200 shadow-sm">
                                                                                                                                                        <span className="text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Basic Monthly Salary</span>
                                                                                                                                                        <p className="text-2xl font-bold text-slate-900 mt-1.5">
                                                                                                                                                            {currency} {basicSalary.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}
                                                                                                                                                        </p>
                                                                                                                                                    </div>

                                                                                                                                                    <div className="p-5 bg-emerald-50/60 rounded-2xl border border-emerald-200 shadow-sm">
                                                                                                                                                        <div className="p-5 bg-emerald-50/70 rounded-2xl border border-emerald-200 shadow-sm">
                                                                                                                                                            <span className="text-[11px] font-semibold text-emerald-700 uppercase tracking-wider">+ Total Allowances</span>
                                                                                                                                                            <p className="text-2xl font-bold text-emerald-800 mt-1.5">
                                                                                                                                                                {currency} {totalAllowances.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}
                                                                                                                                                            </p>
                                                                                                                                                        </div>

                                                                                                                                                        <div className="p-5 bg-rose-50/60 rounded-2xl border border-rose-200 shadow-sm">
                                                                                                                                                            <div className="p-5 bg-rose-50/70 rounded-2xl border border-rose-200 shadow-sm">
                                                                                                                                                                <span className="text-[11px] font-semibold text-rose-700 uppercase tracking-wider">- Total Deductions</span>
                                                                                                                                                                <p className="text-2xl font-bold text-rose-800 mt-1.5">
                                                                                                                                                                    {currency} {totalDeductions.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}
                                                                                                                                                                </p>
                                                                                                                                                            </div>

                                                                                                                                                            <div
                                                                                                                                                                className="p-5 text-white rounded-2xl shadow-md"
                                                                                                                                                                style={{
                                                                                                                                                                    background: 'linear-gradient(135deg, var(--primary-color, #090b4e) 0%, var(--secondary-color, #103c7f) 100%)',
                                                                                                                                                                }}
                                                                                                                                                            >
                                                                                                                                                                <span className="text-[11px] font-semibold text-white/75 uppercase tracking-wider">Net Monthly Take-Home</span>
                                                                                                                                                                <span className="text-[11px] font-semibold text-white/80 uppercase tracking-wider">Net Monthly Take-Home</span>
                                                                                                                                                                <p className="text-2xl font-bold text-white mt-1.5">
                                                                                                                                                                    {currency} {netSalary.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}
                                                                                                                                                                </p>
                                                                                                                                                            </div>
                                                                                                                                                        </div>

                                                                                                                                                        <div className="bg-white rounded-2xl p-6 border border-slate-200 shadow-sm space-y-5">
                                                                                                                                                            <div className="flex flex-wrap items-center justify-between gap-3 pb-4 border-b border-slate-100">
                                                                                                                                                                <div className="flex items-center gap-3">
                                                                                                                                                                    <div className="p-2.5 bg-primary-light text-primary rounded-xl">
                                                                                                                                                                        <FiCreditCard className="w-5 h-5" />
                                                                                                                                                                    </div>
                                                                                                                                                                    <div>
                                                                                                                                                                        <h3 className="text-base font-bold text-slate-900">Payment &amp; Bank Account Credentials</h3>
                                                                                                                                                                        <p className="text-xs text-slate-500">Selected payout mode and registered bank details</p>
                                                                                                                                                                        <p className="text-xs text-slate-500">Selected payout mode and registered banking identifiers</p>
                                                                                                                                                                    </div>
                                                                                                                                                                </div>
                                                                                                                                                                <span className="px-3 py-1 bg-emerald-50 text-emerald-700 rounded-full text-xs font-semibold border border-emerald-200">
                                                                                                                                                                    {employee.payment_type || 'Bank Transfer'}
                                                                                                                                                                </span>
                                                                                                                                                            </div>

                                                                                                                                                            <div className="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 lg:grid-cols-4 gap-3.5">
                                                                                                                                                                <InfoField label="Payment Method" value={employee.payment_type || 'Bank Transfer'} icon={<FiCreditCard />} />
                                                                                                                                                                {employee.bank_name && <InfoField label="Bank / Provider Name" value={employee.bank_name} icon={<FiCreditCard />} />}
                                                                                                                                                                {employee.bank_account_number && <InfoField label="Account Number" value={employee.bank_account_number} icon={<FiCreditCard />} isMono />}
                                                                                                                                                                {employee.bank_code && <InfoField label={isIndiaMode ? 'IFSC Code' : 'SWIFT / Bank Code'} value={employee.bank_code} icon={<FiCreditCard />} isMono />}
                                                                                                                                                                {employee.bank_branch && <InfoField label="Branch Name" value={employee.bank_branch} icon={<FiMapPin />} />}
                                                                                                                                                                {employee.iban && <InfoField label="IBAN Number" value={employee.iban} icon={<FiCreditCard />} isMono />}
                                                                                                                                                                {employee.upi_id && <InfoField label="UPI / VPA ID" value={employee.upi_id} icon={<FiCreditCard />} isMono />}
                                                                                                                                                                {employee.pan_number && <InfoField label="PAN / Tax ID" value={employee.pan_number} icon={<FiCreditCard />} isMono />}
                                                                                                                                                                <InfoField
                            <div className="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-3 lg:grid-cols-4 gap-x-6 gap-y-5">
                                                                                                                                                                    <SpecItem label="Payment Method" value={employee.payment_type || 'Bank Transfer'} />
                                                                                                                                                                    {employee.bank_name && <SpecItem label="Bank / Provider Name" value={employee.bank_name} />}
                                                                                                                                                                    {employee.bank_account_number && <SpecItem label="Account Number" value={employee.bank_account_number} isMono copyKey="bank_acct" />}
                                                                                                                                                                    {employee.bank_code && <SpecItem label={isIndiaMode ? 'IFSC Code' : 'SWIFT / Bank Code'} value={employee.bank_code} isMono copyKey="bank_code" />}
                                                                                                                                                                    {employee.bank_branch && <SpecItem label="Branch Name" value={employee.bank_branch} />}
                                                                                                                                                                    {employee.iban && <SpecItem label="IBAN Number" value={employee.iban} isMono copyKey="bank_iban" />}
                                                                                                                                                                    {employee.upi_id && <SpecItem label="UPI / VPA ID" value={employee.upi_id} isMono copyKey="bank_upi" />}
                                                                                                                                                                    {employee.pan_number && <SpecItem label="PAN / Tax ID" value={employee.pan_number} isMono copyKey="bank_pan" />}
                                                                                                                                                                    <SpecItem
                                                                                                                                                                        label="Overtime Eligibility"
                                                                                                                                                                        value={employee.no_overtime ? 'Excluded from Overtime' : 'Eligible for Overtime'}
                                                                                                                                                                        icon={<FiClock />}
                                                                                                                                                                    />
                                                                                                                                                                </div>
                                                                                                                                                            </div>

                                                                                                                                                            {(employee.salary_structures || employee.salaryStructures || []).length > 0 && (
                                                                                                                                                                {
                                                                                                                                                                    salaryStructures.length > 0 && (
                                                                                                                                                                        <div className="bg-white rounded-2xl p-6 border border-slate-200 shadow-sm space-y-4">
                                                                                                                                                                            <h4 className="text-sm font-bold text-slate-900">Configured Salary Components</h4>
                                                                                                                                                                            <div className="flex items-center justify-between">
                                                                                                                                                                                <div className="flex items-center gap-2.5">
                                                                                                                                                                                    <FiTrendingUp className="w-4 h-4 text-primary" />
                                                                                                                                                                                    <h4 className="text-sm font-bold text-slate-900">Configured Salary Components</h4>
                                                                                                                                                                                </div>
                                                                                                                                                                                <span className="text-xs text-slate-500">
                                                                                                                                                                                    {salaryStructures.length} {salaryStructures.length === 1 ? 'component' : 'components'}
                                                                                                                                                                                </span>
                                                                                                                                                                            </div>
                                                                                                                                                                            <div className="overflow-hidden border border-slate-200 rounded-xl">
                                                                                                                                                                                <div className="overflow-x-auto">
                                                                                                                                                                                    <table className="min-w-full divide-y divide-slate-200 text-left text-xs">
                                                                                                                                                                                        <thead className="bg-slate-50 text-[11px] font-semibold text-slate-500 uppercase tracking-wider">
                                                                                                                                                                                            <tr>
                                                                                                                                                                                                <th className="px-4 py-3">Component</th>
                                                                                                                                                                                                <th className="px-4 py-3">Type</th>
                                                                                                                                                                                                <th className="px-4 py-3">Calculation</th>
                                                                                                                                                                                                <th className="px-4 py-3 text-right">Amount ({currency})</th>
                                                                                                                                                                                            </tr>
                                                                                                                                                                                        </thead>
                                                                                                                                                                                        <tbody className="divide-y divide-slate-100 bg-white text-slate-700">
                                                                                                                                                                                            {(employee.salary_structures || employee.salaryStructures).map((struct, idx) => {
                                                                                                                                                                                                {
                                                                                                                                                                                                    salaryStructures.map((struct, idx) => {
                                                                                                                                                                                                        const compType = struct.component?.type || struct.type;
                                                                                                                                                                                                        const isAllowance = compType === 'allowance' || compType === 'earning';
                                                                                                                                                                                                        const amt = parseFloat(struct.amount) || 0;
                                                                                                                                                                                                        const effectiveAmt = struct.value_type === 'percentage' ? (basicSalary * amt) / 100 : amt;
                                                                                                                                                                                                        return (
                                                                                                                                                                                                            <tr key={idx} className="hover:bg-slate-50/60">
                                                                                                                                                                                                                <td className="px-4 py-3 font-semibold text-slate-900">{struct.component?.name || struct.name || 'Component'}</td>
                                                                                                                                                                                                                <td className="px-4 py-3">
                                                                                                                                                                                                                    <span className={`inline-flex px-2.5 py-0.5 rounded-full text-[10px] font-semibold ${isAllowance ? 'bg-emerald-50 text-emerald-700' : 'bg-rose-50 text-rose-700'}`}>
                                                                                                                                                                                                                        {compType?.toUpperCase()}
                                                                                                                                                                                                                    </span>
                                                                                                                                                                                                                </td>
                                                                                                                                                                                                                <td className="px-4 py-3 font-medium text-slate-500">
                                                                                                                                                                                                                    {struct.value_type === 'percentage' ? `${struct.amount}% of Basic` : 'Flat Amount'}
                                                                                                                                                                                                                </td>
                                                                                                                                                                                                                <td className={`px-4 py-3 text-right font-bold tabular-nums ${isAllowance ? 'text-emerald-600' : 'text-rose-600'}`}>
                                                                                                                                                                                                                    {isAllowance ? '+' : '-'} {parseFloat(struct.amount).toLocaleString(undefined, { minimumFractionDigits: 2 })}
                                                                                                                                                                                                                    {isAllowance ? '+' : '-'} {effectiveAmt.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}
                                                                                                                                                                                                                </td>
                                                                                                                                                                                                            </tr>
                                                                                                                                                                                                        );
                                                                                                                                                                                                    })
                                                                                                                                                                                                }
                                            </tbody>
                                                                                                                                                                                        <tfoot className="bg-slate-50 border-t border-slate-200 font-bold text-slate-900 tabular-nums">
                                                                                                                                                                                            <tr>
                                                                                                                                                                                                <td colSpan={3} className="px-4 py-3 text-right text-xs uppercase tracking-wider text-slate-500">
                                                                                                                                                                                                    Net Monthly Take-Home (Basic + Allowances - Deductions)
                                                                                                                                                                                                </td>
                                                                                                                                                                                                <td className="px-4 py-3 text-right text-sm text-primary">
                                                                                                                                                                                                    {currency} {netSalary.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 })}
                                                                                                                                                                                                </td>
                                                                                                                                                                                            </tr>
                                                                                                                                                                                        </tfoot>
                                                                                                                                                                                    </table>
                                                                                                                                                                                </div>
                                                                                                                                                                            </div>
                                                                                                                                                                        </div>
                                                                                                                                                                    )
                                                                                                                                                                }
                    </div>
                )}

                                                                                                                                                        {/* ============================================================== */}
                                                                                                                                                        {/* TAB 4: COMPLIANCE & DOCUMENTS */}
                                                                                                                                                        {/* ============================================================== */}
                                                                                                                                                        {activeTab === 'documents' && (
                                                                                                                                                            <div className="bg-white rounded-2xl p-6 border border-slate-200 shadow-sm space-y-6">
                                                                                                                                                                <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-4 pb-4 border-b border-slate-100">
                                                                                                                                                                    <div className="flex flex-col lg:flex-row lg:items-center justify-between gap-4 pb-4 border-b border-slate-100">
                                                                                                                                                                        <div className="flex items-center gap-3">
                                                                                                                                                                            <div className="p-2.5 bg-primary-light text-primary rounded-xl">
                                                                                                                                                                                <FiFileText className="w-5 h-5" />
                                                                                                                                                                            </div>
                                                                                                                                                                            <div>
                                                                                                                                                                                <h3 className="text-base font-bold text-slate-900">Official Compliance &amp; Documents</h3>
                                                                                                                                                                                <p className="text-xs text-slate-500">Preview, inspect, download, and verify employee certificates &amp; files</p>
                                                                                                                                                                                <p className="text-xs text-slate-500">Preview, download, and track expiry across employee certificates &amp; IDs</p>
                                                                                                                                                                            </div>
                                                                                                                                                                        </div>

                                                                                                                                                                        <div className="flex flex-wrap items-center gap-2.5">
                                                                                                                                                                            <span className="text-xs font-semibold px-3 py-1 bg-primary-light text-primary rounded-full">
                                                                                                                                                                                {attachedDocsCount} Files Recorded
                                                                                                                                                                            </span>
                                                                                                                                                                            <div className="inline-flex items-center p-1 bg-slate-100 rounded-xl border border-slate-200/80">
                                                                                                                                                                                {[
                                                                                                                                                                                    { id: 'all', label: `All (${documentsList.length})` },
                                                                                                                                                                                    { id: 'uploaded', label: `Uploaded (${attachedDocsCount})` },
                                                                                                                                                                                    { id: 'pending', label: `Missing (${pendingDocsCount})` },
                                                                                                                                                                                ].map(filterOpt => (
                                                                                                                                                                                    <button
                                                                                                                                                                                        key={filterOpt.id}
                                                                                                                                                                                        type="button"
                                                                                                                                                                                        onClick={() => setDocFilter(filterOpt.id)}
                                                                                                                                                                                        className={`px-2.5 py-1 rounded-lg text-[11px] font-semibold transition-all ${docFilter === filterOpt.id
                                                                                                                                                                                                ? 'bg-white text-slate-900 shadow-sm'
                                                                                                                                                                                                : 'text-slate-500 hover:text-slate-800'
                                                                                                                                                                                            }`}
                                                                                                                                                                                    >
                                                                                                                                                                                        {filterOpt.label}
                                                                                                                                                                                    </button>
                                                                                                                                                                                ))}
                                                                                                                                                                            </div>

                                                                                                                                                                            <Link
                                                                                                                                                                                href={employeeRoute('employees.documents.index', employee)}
                                                                                                                                                                                className="inline-flex items-center gap-1.5 px-3.5 py-2 bg-primary hover:brightness-110 text-white rounded-xl text-xs font-semibold shadow-sm transition-all whitespace-nowrap"
                                                                                                                                                                            >
                                                                                                                                                                                <FiPlus className="w-3.5 h-3.5" />
                                                                                                                                                                                <span>Upload / Manage Documents</span>
                                                                                                                                                                            </Link>
                                                                                                                                                                        </div>
                                                                                                                                                                    </div>

                                                                                                                                                                    <div className="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
                                                                                                                                                                        {documentsList.map(doc => {
                                                                                                                                                                            const hasFile = !!doc.file;
                                                                                                                                                                            {
                                                                                                                                                                                filteredDocuments.map(doc => {
                                                                                                                                                                                    const hasFile = Boolean(doc.file);
                                                                                                                                                                                    const hasData = hasFile || doc.number || doc.expiry;
                                                                                                                                                                                    const expiryMeta = getExpiryMeta(doc.expiry);

                                                                                                                                                                                    return (
                                                                                                                                                                                        <div
                                                                                                                                                                                            key={doc.id}
                                                                                                                                                                                            className={`p-4 rounded-xl border transition-all flex flex-col justify-between ${hasFile
                                                                                                                                                                                                    ? 'bg-white border-slate-200 shadow-sm hover:border-primary/40'
                                                                                                                                                                                                    : hasData
                                                                                                                                                                                                        ? 'bg-slate-50/70 border-slate-200'
                                                                                                                                                                                                        : 'bg-slate-50/40 border-dashed border-slate-200 opacity-75'
                                                    : 'bg-slate-50/40 border-dashed border-slate-200 opacity-80'
                                        }`}
                                    >
                                                                                                                                                                        <div>
                                                                                                                                                                            <div className="flex items-start justify-between gap-2.5 mb-3">
                                                                                                                                                                                <div className="flex items-center gap-2.5 min-w-0">
                                                                                                                                                                                    <div className={`p-2 rounded-lg shrink-0 ${hasFile ? 'bg-primary-light text-primary' : 'bg-slate-100 text-slate-400'}`}>
                                                                                                                                                                                        <FiFileText className="w-4 h-4" />
                                                                                                                                                                                    </div>
                                                                                                                                                                                    <div className="min-w-0">
                                                                                                                                                                                        <span className="text-[10px] font-semibold text-slate-400 uppercase tracking-wider block truncate">{doc.category}</span>
                                                                                                                                                                                        <h4 className="text-xs font-bold text-slate-900 truncate" title={doc.title}>{doc.title}</h4>
                                                                                                                                                                                    </div>
                                                                                                                                                                                </div>
                                                                                                                                                                                {hasFile ? (
                                                                                                                                                                                    <span className="inline-flex items-center gap-1 px-2 py-0.5 bg-emerald-50 text-emerald-700 rounded-md text-[10px] font-semibold border border-emerald-200 shrink-0">
                                                                                                                                                                                        <FiCheckCircle className="w-3 h-3" />
                                                                                                                                                                                        <span>Uploaded</span>
                                                                                                                                                                                    </span>
                                                                                                                                                                                ) : (
                                                    <span className="text-[10px] font-medium text-slate-400 bg-slate-100 px-2 py-0.5 rounded-md shrink-0">Pending</span>
                                                    <span className="text-[10px] font-medium text-slate-400 bg-slate-100 px-2 py-0.5 rounded-md shrink-0">Missing</span>
                                                                                                                                                                                )}
                                                                                                                                                                            </div>

                                                                                                                                                                            {(doc.number || doc.expiry || doc.notes) && (
                                                                                                                                                                                <div className="p-2.5 bg-slate-50 rounded-lg text-xs space-y-1 mb-3 border border-slate-100">
                                                                                                                                                                                    <div className="p-2.5 bg-slate-50 rounded-lg text-xs space-y-1.5 mb-3 border border-slate-100">
                                                                                                                                                                                        {doc.number && (
                                                                                                                                                                                            <div className="flex items-center justify-between gap-2">
                                                                                                                                                                                                <span className="text-[11px] text-slate-500">ID / Number:</span>
                                                                                                                                                                                                <span className="font-mono font-semibold text-slate-800 truncate">{doc.number}</span>
                                                                                                                                                                                            </div>
                                                                                                                                                                                        )}
                                                                                                                                                                                        {doc.expiry && (
                                                                                                                                                                                            <div className="flex items-center justify-between gap-2">
                                                                                                                                                                                                <span className="text-[11px] text-slate-500">Expiry Date:</span>
                                                                                                                                                                                                <span className="font-semibold text-slate-800">{formatDate(doc.expiry)}</span>
                                                                                                                                                                                                <div className="flex items-center gap-1.5">
                                                                                                                                                                                                    <span className="font-semibold text-slate-800">{formatDate(doc.expiry)}</span>
                                                                                                                                                                                                    {expiryMeta && (
                                                                                                                                                                                                        <span className={`px-1.5 py-0.5 rounded text-[9px] font-bold border ${expiryMeta.className}`}>
                                                                                                                                                                                                            {expiryMeta.label}
                                                                                                                                                                                                        </span>
                                                                                                                                                                                                    )}
                                                                                                                                                                                                </div>
                                                                                                                                                                                            </div>
                                                                                                                                                                                        )}
                                                                                                                                                                                        {doc.notes && (
                                                                                                                                                                                            <p className="text-[11px] text-slate-500 italic mt-1">{doc.notes}</p>
                                                                                                                                                                                        )}
                                                                                                                                                                                    </div>
                                            )}
                                                                                                                                                                                </div>

                                        {hasFile ? (
                                                                                                                                                                                <div className="flex items-center gap-2 pt-3 border-t border-slate-100 mt-2">
                                                                                                                                                                                    <button
                                                                                                                                                                                        type="button"
                                                                                                                                                                                        onClick={() => openLightbox(doc.file, `${employee.name} - ${doc.title}`)}
                                                                                                                                                                                        className="flex-1 inline-flex items-center justify-center gap-1.5 py-2 bg-primary-light hover:opacity-85 text-primary rounded-lg text-xs font-semibold transition-all"
                                                                                                                                                                                    >
                                                                                                                                                                                        <FiEye className="w-3.5 h-3.5" />
                                                                                                                                                                                        <span>Preview</span>
                                                                                                                                                                                    </button>
                                                                                                                                                                                    <a
                                                                                                                                                                                        href={getFileUrl(doc.file)}
                                                                                                                                                                                        download
                                                                                                                                                                                        className="p-2 text-slate-500 hover:text-slate-800 hover:bg-slate-100 rounded-lg transition-colors border border-slate-200"
                                                                                                                                                                                        title="Download File"
                                                                                                                                                                                    >
                                                                                                                                                                                        <FiDownload className="w-4 h-4" />
                                                                                                                                                                                    </a>
                                                                                                                                                                                </div>
                                                                                                                                                                            ) : (
                                                                                                                                                                                <div className="pt-3 border-t border-slate-100 mt-2">
                                                                                                                                                                                    <Link
                                                                                                                                                                                        href={employeeRoute('employees.documents.index', employee)}
                                                                                                                                                                                        className="w-full inline-flex items-center justify-center gap-1.5 py-1.5 bg-slate-50 hover:bg-slate-100 text-slate-600 rounded-lg text-xs font-medium transition-colors border border-slate-200"
                                                                                                                                                                                    >
                                                                                                                                                                                        <FiPlus className="w-3.5 h-3.5 text-slate-400" />
                                                                                                                                                                                        <span>Upload Document</span>
                                                                                                                                                                                    </Link>
                                                                                                                                                                                </div>
                                                                                                                                                                            )}
                                                                                                                                                                        </div>
                                                                                                                                                                        );
                            })}
                                                                                                                                                                    </div>
                                                                                                                                                                </div>
                )}

                                                                                                                                                                {/* ============================================================== */}
                                                                                                                                                                {/* TAB 5: SCHEDULE & CONTRACT */}
                                                                                                                                                                {/* ============================================================== */}
                                                                                                                                                                {activeTab === 'schedule' && (
                                                                                                                                                                    <div className="space-y-5">

                                                                                                                                                                        {/* Contract Period Card */}
                                                                                                                                                                        <div className="bg-white rounded-2xl p-6 border border-slate-200 shadow-sm space-y-5">
                                                                                                                                                                            <div className="flex items-center gap-3 pb-4 border-b border-slate-100">
                                                                                                                                                                                <div className="p-2.5 bg-primary-light text-primary rounded-xl">
                                                                                                                                                                                    <FiClock className="w-5 h-5" />
                                                                                                                                                                                </div>
                                                                                                                                                                                <div>
                                                                                                                                                                                    <h3 className="text-base font-bold text-slate-900">Contract &amp; Shift Schedule</h3>
                                                                                                                                                                                    <p className="text-xs text-slate-500">Contract timeline, leave availability, and shift parameters</p>
                                                                                                                                                                                </div>
                                                                                                                                                                            </div>

                                                                                                                                                                            <div className="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-4 gap-3.5">
                                                                                                                                                                                <InfoField label="Contract Duration" value={employee.contract_duration} icon={<FiClock />} />
                                                                                                                                                                                <InfoField label="Issue Date" value={formatDate(employee.contract_issue_date)} icon={<FiCalendar />} />
                                                                                                                                                                                <InfoField label="Expiry Date" value={formatDate(employee.contract_expiry_date)} icon={<FiCalendar />} />
                                                                                                                                                                                <InfoField label="Leave Status" value={employee.leave_status || 'Available'} icon={<FiClock />} />
                                                                                                                                                                                <div className="grid grid-cols-1 sm:grid-cols-2 md:grid-cols-4 gap-x-6 gap-y-5">
                                                                                                                                                                                    <SpecItem label="Contract Duration" value={employee.contract_duration} />
                                                                                                                                                                                    <SpecItem label="Issue Date" value={formatDate(employee.contract_issue_date)} />
                                                                                                                                                                                    <SpecItem label="Expiry Date" value={formatDate(employee.contract_expiry_date)} expiryDate={employee.contract_expiry_date} />
                                                                                                                                                                                    <SpecItem label="Leave Status" value={employee.leave_status || 'Available'} />
                                                                                                                                                                                </div>
                                                                                                                                                                            </div>

                                                                                                                                                                            {/* Staff Weekly Offs & Inherited Effective Schedule */}
                                                                                                                                                                            <div className="bg-white rounded-2xl p-6 border border-slate-200 shadow-sm space-y-4">
                                                                                                                                                                                {/* Staff Weekly Offs & 4-Tier Inheritance Summary */}
                                                                                                                                                                                <div className="bg-white rounded-2xl p-6 border border-slate-200 shadow-sm space-y-5">
                                                                                                                                                                                    <div className="flex flex-wrap items-center justify-between gap-3 pb-4 border-b border-slate-100">
                                                                                                                                                                                        <div className="flex items-center gap-3">
                                                                                                                                                                                            <div className="p-2.5 bg-primary-light text-primary rounded-xl">
                                                                                                                                                                                                <FiCalendar className="w-5 h-5" />
                                                                                                                                                                                            </div>
                                                                                                                                                                                            <div>
                                                                                                                                                                                                <h4 className="text-base font-bold text-slate-900">Assigned Weekly Off Days</h4>
                                                                                                                                                                                                <p className="text-xs text-slate-500">Effective weekly off days and custom staff override history</p>
                                                                                                                                                                                                <p className="text-xs text-slate-500">Effective weekly off resolution and historical override schedule</p>
                                                                                                                                                                                            </div>
                                                                                                                                                                                        </div>
                                                                                                                                                                                        <div className="flex flex-wrap items-center gap-2">
                                                                                                                                                                                            <span className="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-xs font-semibold bg-primary-light text-primary">
                                                                                                                                                                                                Active: {weeklyOffInfo.days.length > 0 ? weeklyOffInfo.days.join(', ') : 'None'}
                                                                                                                                                                                            </span>
                                                                                                                                                                                            <span className="px-2.5 py-1 rounded-full text-[11px] font-medium bg-slate-100 text-slate-600">
                                                                                                                                                                                                {weeklyOffSourceLabels[weeklyOffInfo.source] || 'Default'}
                                                                                                                                                                                            </span>
                                                                                                                                                                                            <Link
                                                                                                                                                                                                href={employeeRoute('employees.edit', employee)}
                                                                                                                                                                                                className="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-xs font-semibold text-slate-600 hover:text-primary bg-slate-100 hover:bg-primary-light transition-colors"
                                                                                                                                                                                            >
                                                                                                                                                                                                <FiEdit3 className="w-3 h-3" />
                                                                                                                                                                                                <span>Edit Schedule</span>
                                                                                                                                                                                            </Link>
                                                                                                                                                                                        </div>
                                                                                                                                                                                    </div>

                                                                                                                                                                                    {/* 4-Tier Hierarchy Indicator */}
                                                                                                                                                                                    <div className="grid grid-cols-2 sm:grid-cols-4 gap-2.5">
                                                                                                                                                                                        {[
                                                                                                                                                                                            { key: 'staff', step: 'Tier 1', label: 'Staff Override' },
                                                                                                                                                                                            { key: 'branch', step: 'Tier 2', label: 'Branch Weekly Off' },
                                                                                                                                                                                            { key: 'branch_setting', step: 'Tier 3', label: 'Branch Setting' },
                                                                                                                                                                                            { key: 'global_setting', step: 'Tier 4', label: 'Global Setting' },
                                                                                                                                                                                        ].map((tier) => {
                                                                                                                                                                                            const isCurrent = weeklyOffInfo.source === tier.key;
                                                                                                                                                                                            return (
                                                                                                                                                                                                <div
                                                                                                                                                                                                    key={tier.key}
                                                                                                                                                                                                    className={`px-3.5 py-2.5 rounded-xl border text-xs transition-all ${isCurrent
                                                                                                                                                                                                            ? 'bg-primary-light border-primary/40 text-primary font-semibold'
                                                                                                                                                                                                            : 'bg-slate-50/70 border-slate-200 text-slate-400'
                                                                                                                                                                                                        }`}
                                                                                                                                                                                                >
                                                                                                                                                                                                    <div className="flex items-center justify-between">
                                                                                                                                                                                                        <span className="text-[10px] uppercase tracking-wider font-bold">{tier.step}</span>
                                                                                                                                                                                                        {isCurrent && (
                                                                                                                                                                                                            <span className="inline-flex items-center gap-1 text-[10px] font-bold">
                                                                                                                                                                                                                <FiCheckCircle className="w-3 h-3" />
                                                                                                                                                                                                                Active
                                                                                                                                                                                                            </span>
                                                                                                                                                                                                        )}
                                                                                                                                                                                                    </div>
                                                                                                                                                                                                    <span className="block truncate mt-0.5">{tier.label}</span>
                                                                                                                                                                                                </div>
                                                                                                                                                                                            );
                                                                                                                                                                                        })}
                                                                                                                                                                                    </div>

                                                                                                                                                                                    {groupedWeeklyOffs.length > 0 ? (
                                                                                                                                                                                        <div className="overflow-hidden border border-slate-200 rounded-xl">
                                                                                                                                                                                            <div className="overflow-x-auto">
                                                                                                                                                                                                <table className="min-w-full divide-y divide-slate-200 text-left text-xs">
                                                                                                                                                                                                    <thead className="bg-slate-50 text-[11px] font-semibold text-slate-500 uppercase tracking-wider">
                                                                                                                                                                                                        <tr>
                                                                                                                                                                                                            <th className="px-4 py-3">Effective Date</th>
                                                                                                                                                                                                            <th className="px-4 py-3">Weekly Off Day(s)</th>
                                                                                                                                                                                                            <th className="px-4 py-3 text-right">Status</th>
                                                                                                                                                                                                        </tr>
                                                                                                                                                                                                    </thead>
                                                                                                                                                                                                    <tbody className="divide-y divide-slate-100 bg-white text-slate-700">
                                                                                                                                                                                                        {groupedWeeklyOffs.map((group) => {
                                                                                                                                                                                                            const isActive = group.effectiveDate === weeklyOffInfo.effectiveDate;
                                                                                                                                                                                                            const isUpcoming = group.effectiveDate !== 'Unscheduled' && group.effectiveDate > todayStr;
                                                                                                                                                                                                            return (
                                                                                                                                                                                                                <tr key={group.effectiveDate} className="hover:bg-slate-50/50">
                                                                                                                                                                                                                    <td className="px-4 py-3 font-medium text-slate-700 whitespace-nowrap">
                                                                                                                                                                                                                        {formatDate(group.effectiveDate) || group.effectiveDate}
                                                                                                                                                                                                                    </td>
                                                                                                                                                                                                                    <td className="px-4 py-3">
                                                                                                                                                                                                                        <div className="flex flex-wrap gap-1.5">
                                                                                                                                                                                                                            {group.days.map((day) => (
                                                                                                                                                                                                                                <span
                                                                                                                                                                                                                                    key={day}
                                                                                                                                                                                                                                    className="inline-flex items-center px-2.5 py-0.5 rounded-md bg-primary-light text-primary font-semibold"
                                                                                                                                                                                                                                >
                                                                                                                                                                                                                                    {day}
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
                                                                                                                                                                                        <div className="p-4 bg-slate-50 rounded-xl border border-slate-200 text-xs text-slate-600">
                                                                                                                                                                                            No staff-specific weekly off overrides configured. Inheriting{' '}
                                                                                                                                                                                            <span className="font-semibold text-primary">
                                                                                                                                                                                                {weeklyOffInfo.days.length > 0 ? weeklyOffInfo.days.join(', ') : 'no weekly off days'}
                                                                                                                                                                                            </span>{' '}
                                                                                                                                                                                            from <span className="font-medium">{weeklyOffSourceLabels[weeklyOffInfo.source] || 'Default Settings'}</span>.
                                                                                                                                                                                        </div>
                                                                                                                                                                                    )}
                                                                                                                                                                                </div>
                                                                                                                                                                            </div>
                )}
                                                                                                                                                                        </div>

                                                                                                                                                                        {/* Lightbox / Media Viewer */}
                                                                                                                                                                        <Lightbox
                                                                                                                                                                            isOpen={lightbox.isOpen}
                                                                                                                                                                            onClose={() => setLightbox({ ...lightbox, isOpen: false })}
                                                                                                                                                                            src={lightbox.src}
                                                                                                                                                                            type={lightbox.type}
                                                                                                                                                                            title={lightbox.title}
                                                                                                                                                                        />

                                                                                                                                                                        {/* Confirmation Modals */}
                                                                                                                                                                        <ConfirmationModal
                                                                                                                                                                            show={confirmingApproval}
                                                                                                                                                                            title="Approve Employee"
                                                                                                                                                                            message={`Are you sure you want to approve ${employee.name}? Their profile will become active immediately.`}
                                                                                                                                                                            onConfirm={confirmApprove}
                                                                                                                                                                            onClose={() => setConfirmingApproval(false)}
                                                                                                                                                                            type="info"
                                                                                                                                                                        />

                                                                                                                                                                        <ConfirmationModal
                                                                                                                                                                            show={confirmingDelete}
                                                                                                                                                                            title="Delete Employee"
                                                                                                                                                                            message={`Are you sure you want to permanently delete ${employee.name}? This action cannot be undone.`}
                                                                                                                                                                            onConfirm={confirmDelete}
                                                                                                                                                                            onClose={() => setConfirmingDelete(false)}
                                                                                                                                                                            type="danger"
                                                                                                                                                                        />

                                                                                                                                                                        {/* Salary Modification Approval/Rejection Modal */}
                                                                                                                                                                        <Modal
                                                                                                                                                                            show={salaryActionModal.isOpen}
                                                                                                                                                                            onClose={() => setSalaryActionModal(prev => ({ ...prev, isOpen: false }))}
                                                                                                                                                                            maxWidth="md"
                                                                                                                                                                        >
                                                                                                                                                                            <div className="p-6 space-y-4">
                                                                                                                                                                                <div className="flex items-center gap-3">
                                                                                                                                                                                    <div
                                                                                                                                                                                        className={`h-10 w-10 rounded-full flex items-center justify-center text-lg font-bold ${salaryActionModal.type === 'approve'
                                                                                                                                                                                                ? 'bg-emerald-100 text-emerald-700'
                                                                                                                                                                                                : 'bg-rose-100 text-rose-700'
                                                                                                                                                                                            }`}
                                                                                                                                                                                    >
                                                                                                                                                                                        {salaryActionModal.type === 'approve' ? <FiCheck /> : <FiX />}
                                                                                                                                                                                    </div>
                                                                                                                                                                                    <div>
                                                                                                                                                                                        <h3 className="text-base font-bold text-slate-900">
                                                                                                                                                                                            {salaryActionModal.type === 'approve'
                                                                                                                                                                                                ? 'Approve Salary Revision'
                                                                                                                                                                                                : 'Reject Salary Revision'}
                                                                                                                                                                                        </h3>
                                                                                                                                                                                        <p className="text-xs text-slate-500">
                                                                                                                                                                                            {salaryActionModal.type === 'approve'
                                                                                                                                                                                                ? `This will update ${employee.name}'s basic salary to ${currency} ${Number(pending_salary_modification?.proposed_basic_salary || 0).toLocaleString()} immediately.`
                                                                                                                                                                                                : `Decline the proposed salary revision for ${employee.name}.`}
                                                                                                                                                                                        </p>
                                                                                                                                                                                    </div>
                                                                                                                                                                                </div>

                                                                                                                                                                                <div>
                                                                                                                                                                                    <label className="block text-xs font-semibold text-slate-700 mb-1">
                                                                                                                                                                                        Reviewer Remarks / Notes (Optional)
                                                                                                                                                                                    </label>
                                                                                                                                                                                    <textarea
                                                                                                                                                                                        rows={3}
                                                                                                                                                                                        value={salaryActionModal.notes}
                                                                                                                                                                                        onChange={(e) => setSalaryActionModal(prev => ({ ...prev, notes: e.target.value }))}
                                                                                                                                                                                        placeholder={
                                                                                                                                                                                            salaryActionModal.type === 'approve'
                                                                                                                                                                                                ? 'e.g. Approved as per appraisal'
                                                                                                                                                                                                : 'e.g. Salary adjustment budget not approved'
                                                                                                                                                                                        }
                                                                                                                                                                                        className="w-full text-xs rounded-xl border-slate-200 focus:border-primary focus:ring-primary"
                                                                                                                                                                                    />
                                                                                                                                                                                </div>

                                                                                                                                                                                <div className="flex items-center justify-end gap-2 pt-2 border-t border-slate-100">
                                                                                                                                                                                    <button
                                                                                                                                                                                        type="button"
                                                                                                                                                                                        onClick={() => setSalaryActionModal(prev => ({ ...prev, isOpen: false }))}
                                                                                                                                                                                        className="px-4 py-2 text-xs font-semibold text-slate-600 hover:bg-slate-100 rounded-xl transition"
                                                                                                                                                                                    >
                                                                                                                                                                                        Cancel
                                                                                                                                                                                    </button>
                                                                                                                                                                                    <button
                                                                                                                                                                                        type="button"
                                                                                                                                                                                        disabled={salaryActionModal.processing}
                                                                                                                                                                                        onClick={submitSalaryAction}
                                                                                                                                                                                        className={`px-4 py-2 text-xs font-bold text-white rounded-xl transition shadow-sm ${salaryActionModal.type === 'approve'
                                                                                                                                                                                                ? 'bg-emerald-600 hover:bg-emerald-700'
                                                                                                                                                                                                : 'bg-rose-600 hover:bg-rose-700'
                                                                                                                                                                                            }`}
                                                                                                                                                                                    >
                                                                                                                                                                                        {salaryActionModal.processing
                                                                                                                                                                                            ? 'Processing...'
                                                                                                                                                                                            : salaryActionModal.type === 'approve'
                                                                                                                                                                                                ? 'Confirm Approval'
                                                                                                                                                                                                : 'Confirm Rejection'}
                                                                                                                                                                                    </button>
                                                                                                                                                                                </div>
                                                                                                                                                                            </div>
                                                                                                                                                                        </Modal>
                                                                                                                                                                    </AuthenticatedLayout>
                                                                                                                                                                );

                                                                                                                                                                // Reusable Info Card Helper
                                                                                                                                                                function InfoField({label, value, icon, isMono = false}) {
        const hasValue = value && value !== '-';
                                                                                                                                                                // Clean Key-Value Spec Helper with optional Copy & Expiry Health Indicator
                                                                                                                                                                function SpecItem({label, value, isMono = false, copyKey = null, expiryDate = null}) {
        const hasValue = Boolean(value && value !== '-');
                                                                                                                                                                const expiryMeta = expiryDate ? getExpiryMeta(expiryDate) : null;

                                                                                                                                                                return (
                                                                                                                                                                <div className="p-3.5 bg-slate-50/75 hover:bg-slate-100/80 transition-colors rounded-xl border border-slate-200/80">
                                                                                                                                                                    <span className="text-[10px] font-semibold text-slate-400 uppercase tracking-wider flex items-center gap-1.5 mb-1">
                                                                                                                                                                        {icon && <span className="opacity-75 text-slate-400">{icon}</span>}
                                                                                                                                                                        <span className="truncate">{label}</span>
                                                                                                                                                                        <div className="pb-3 border-b border-slate-100 min-w-0 group">
                                                                                                                                                                            <span className="text-[11px] font-medium text-slate-400 block mb-1 truncate">
                                                                                                                                                                                {label}
                                                                                                                                                                            </span>
                                                                                                                                                                            <p className={`text-xs truncate ${hasValue ? (isMono ? 'font-mono text-slate-900 font-bold' : 'text-slate-900 font-semibold') : 'text-slate-400 italic font-medium'}`}>
                                                                                                                                                                                {value || '-'}
                                                                                                                                                                            </p>
                                                                                                                                                                            <div className="flex items-center justify-between gap-2 min-w-0">
                                                                                                                                                                                <div className="flex items-center gap-2 min-w-0">
                                                                                                                                                                                    <span
                                                                                                                                                                                        className={`text-xs truncate ${hasValue
                                                                                                                                                                                                ? (isMono ? 'font-mono text-slate-900 font-bold' : 'text-slate-900 font-semibold')
                                                                                                                                                                                                : 'text-slate-400 italic font-normal'
                                                                                                                                                                                            }`}
                                                                                                                                                                                        title={hasValue ? String(value) : undefined}
                                                                                                                                                                                    >
                                                                                                                                                                                        {value || 'Not provided'}
                                                                                                                                                                                    </span>
                                                                                                                                                                                    {expiryMeta && hasValue && (
                                                                                                                                                                                        <span className={`px-1.5 py-0.5 rounded text-[10px] font-semibold border shrink-0 ${expiryMeta.className}`}>
                                                                                                                                                                                            {expiryMeta.label}
                                                                                                                                                                                        </span>
                                                                                                                                                                                    )}
                                                                                                                                                                                </div>
                                                                                                                                                                                {copyKey && hasValue && (
                                                                                                                                                                                    <button
                                                                                                                                                                                        type="button"
                                                                                                                                                                                        onClick={() => handleCopy(copyKey, value)}
                                                                                                                                                                                        className="p-1 rounded text-slate-300 group-hover:text-slate-600 hover:bg-slate-100 transition-colors shrink-0"
                                                                                                                                                                                        title={`Copy ${label}`}
                                                                                                                                                                                    >
                                                                                                                                                                                        {copiedKey === copyKey ? (
                                                                                                                                                                                            <FiCheck className="w-3 h-3 text-emerald-600" />
                                                                                                                                                                                        ) : (
                                                                                                                                                                                            <FiCopy className="w-3 h-3" />
                                                                                                                                                                                        )}
                                                                                                                                                                                    </button>
                                                                                                                                                                                )}
                                                                                                                                                                            </div>
                                                                                                                                                                        </div>
                                                                                                                                                                        );
    }
}
