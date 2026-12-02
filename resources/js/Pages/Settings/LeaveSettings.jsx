import SettingsLayout from './SettingsLayout';
import { useForm, router } from '@inertiajs/react';
import { useState, useEffect } from 'react';
import { FiGlobe, FiMapPin, FiLayers, FiShield } from 'react-icons/fi';

const toBool = (val, fallback = false) => {
    if (val === undefined || val === null) return fallback;
    if (typeof val === 'boolean') return val;
    if (val === 1 || val === '1' || val === 'true') return true;
    if (val === 0 || val === '0' || val === 'false' || val === '') return false;
    return Boolean(val);
};

export default function LeaveSettings({
    settings = {},
    companies = [],
    availableRoles = [],
    selected_company_id = null,
    is_admin = false,
}) {
    const [scopeType, setScopeType] = useState(
        selected_company_id ? 'company' : (is_admin ? 'global' : 'company')
    );
    const [selectedCompany, setSelectedCompany] = useState(
        selected_company_id || (companies[0]?.id || '')
    );

    const parseRoles = (raw, fallback) => {
        if (Array.isArray(raw)) return raw;
        if (typeof raw === 'string') {
            try {
                const parsed = JSON.parse(raw);
                if (Array.isArray(parsed)) return parsed;
            } catch (_) {}
        }
        return fallback;
    };

    const { data, setData, post, processing, errors } = useForm({
        scope_type: scopeType,
        company_id: scopeType === 'company' ? selectedCompany : null,
        leave_accrual_method: settings.leave_accrual_method || 'monthly',
        carry_forward_enabled: toBool(settings.carry_forward_enabled, true),
        max_carry_forward_days: settings.max_carry_forward_days ?? 10,
        leave_approval_workflow: settings.leave_approval_workflow || 'multi',
        leave_l1_approver_roles: parseRoles(settings.leave_l1_approver_roles, ['manager']),
        leave_l2_approver_roles: parseRoles(settings.leave_l2_approver_roles, ['hr', 'admin']),
        leave_require_manager_before_hr: toBool(settings.leave_require_manager_before_hr, true),
        leave_allow_admin_override: toBool(settings.leave_allow_admin_override, true),
        leave_no_manager_fallback: settings.leave_no_manager_fallback || 'hr',
        minimum_notice_period: settings.minimum_notice_period ?? 3,
        max_consecutive_days: settings.max_consecutive_days ?? 15,
        negative_balance_allowed: toBool(settings.negative_balance_allowed, false),
        probation_leave_eligibility: toBool(settings.probation_leave_eligibility, false),
        enable_leave_attachment: toBool(settings.enable_leave_attachment, false),
        attachment_max_size_mb: settings.attachment_max_size_mb ?? 5,
        attachment_allowed_types: settings.attachment_allowed_types || 'pdf,jpg,jpeg,png,doc,docx',
    });

    useEffect(() => {
        setData(d => ({
            ...d,
            scope_type: scopeType,
            company_id: scopeType === 'company' ? selectedCompany : null,
        }));
    }, [scopeType, selectedCompany]);

    const handleScopeChange = (newScope) => {
        if (newScope === 'global' && !is_admin) return;
        setScopeType(newScope);
        const params = newScope === 'company' && selectedCompany ? { company_id: selectedCompany } : {};
        router.get(route('settings.leave'), params, { preserveState: false });
    };

    const handleCompanyChange = (cId) => {
        setSelectedCompany(cId);
        router.get(route('settings.leave'), { company_id: cId }, { preserveState: false });
    };

    const toggleRoleInList = (field, slug) => {
        const current = Array.isArray(data[field]) ? data[field] : [];
        if (current.includes(slug)) {
            if (current.length <= 1) return; // keep at least one role
            setData(field, current.filter(r => r !== slug));
        } else {
            setData(field, [...current, slug]);
        }
    };

    const handleSubmit = (e) => {
        e.preventDefault();
        post(route('settings.leave.update'), { preserveScroll: true });
    };

    return (
        <SettingsLayout
            activeTab="leave"
            title="Leave Management"
            description="Configure branch or global leave accrual, multi-level approval rules, and allowed approver roles."
        >
            <form onSubmit={handleSubmit} className="space-y-5">
                {/* Configuration Scope Selector */}
                <div className="glass-card premium-shadow rounded-lg p-4 sm:p-5 border border-white/40 bg-white">
                    <div className="flex flex-col md:flex-row md:items-center justify-between gap-4">
                        <div className="flex items-center gap-3">
                            <div className="p-2 bg-rose-600 text-white rounded-lg shadow-lg shadow-rose-200">
                                <FiLayers className="h-5 w-5" />
                            </div>
                            <div>
                                <h3 className="text-base font-medium text-gray-900">Configuration Scope</h3>
                                <p className="text-xs text-gray-500 mt-0.5">
                                    {is_admin
                                        ? 'Set global leave defaults or customize multi-level approval per branch.'
                                        : 'Configure leave approval workflow and policies for your assigned branch.'}
                                </p>
                            </div>
                        </div>

                        <div className="flex flex-wrap items-center gap-2">
                            {is_admin && (
                                <div className="inline-flex rounded-lg bg-gray-100 p-1 border border-gray-200 text-xs">
                                    <button
                                        type="button"
                                        onClick={() => handleScopeChange('global')}
                                        className={`flex items-center gap-1.5 px-3 py-1.5 rounded-md font-medium transition-all ${
                                            scopeType === 'global'
                                                ? 'bg-rose-600 text-white shadow-sm'
                                                : 'text-gray-600 hover:text-gray-900'
                                        }`}
                                    >
                                        <FiGlobe size={13} /> Global Default
                                    </button>
                                    {companies.length > 0 && (
                                        <button
                                            type="button"
                                            onClick={() => handleScopeChange('company')}
                                            className={`flex items-center gap-1.5 px-3 py-1.5 rounded-md font-medium transition-all ${
                                                scopeType === 'company'
                                                    ? 'bg-rose-600 text-white shadow-sm'
                                                    : 'text-gray-600 hover:text-gray-900'
                                            }`}
                                        >
                                            <FiMapPin size={13} /> Branch Override
                                        </button>
                                    )}
                                </div>
                            )}

                            {scopeType === 'company' && companies.length > 0 && (
                                <select
                                    value={selectedCompany}
                                    onChange={(e) => handleCompanyChange(e.target.value)}
                                    className="rounded-lg border-gray-200 bg-gray-50 px-3 py-1.5 text-xs font-medium text-gray-700 focus:border-rose-500 focus:ring-rose-500/20"
                                >
                                    {companies.map(c => (
                                        <option key={c.id} value={c.id}>{c.name}</option>
                                    ))}
                                </select>
                            )}
                        </div>
                    </div>
                </div>
                <div className="grid grid-cols-1 xl:grid-cols-3 gap-5">
                    {/* Main Form */}
                    <div className="xl:col-span-2 space-y-5">
                        <div className="glass-card premium-shadow rounded-lg p-5 border border-white/40">
                            <div className="flex items-center gap-3 mb-5">
                                <div className="p-2 bg-rose-600 text-white rounded-lg shadow-lg shadow-rose-200">
                                    <svg className="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z" />
                                    </svg>
                                </div>
                                <h3 className="text-lg font-normal text-gray-900 tracking-normal">Accrual & Policy</h3>
                            </div>

                            <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                                <div className="space-y-1">
                                    <label className="text-xs font-normal text-gray-700 ml-1">Accrual Method</label>
                                    <select
                                        value={data.leave_accrual_method}
                                        onChange={(e) => setData('leave_accrual_method', e.target.value)}
                                        className="w-full rounded-lg border-gray-200 bg-gray-50/50 px-3 py-2 text-sm focus:ring-2 focus:ring-rose-500/10 focus:border-rose-500 transition-all font-normal"
                                    >
                                        <option value="monthly">Monthly</option>
                                        <option value="yearly">Yearly</option>
                                        <option value="custom">Custom</option>
                                    </select>
                                </div>

                                <div className="space-y-1">
                                    <label className="text-xs font-normal text-gray-700 ml-1">Notice Period (days)</label>
                                    <input
                                        type="number"
                                        min="0"
                                        value={data.minimum_notice_period}
                                        onChange={(e) => setData('minimum_notice_period', e.target.value)}
                                        className="w-full rounded-lg border-gray-200 bg-gray-50/50 px-3 py-2 text-sm focus:ring-2 focus:ring-rose-500/10 focus:border-rose-500 transition-all font-normal"
                                    />
                                </div>

                                <div className="space-y-1">
                                    <label className="text-xs font-normal text-gray-700 ml-1">Max Consecutive Days</label>
                                    <input
                                        type="number"
                                        min="0"
                                        value={data.max_consecutive_days}
                                        onChange={(e) => setData('max_consecutive_days', e.target.value)}
                                        className="w-full rounded-lg border-gray-200 bg-gray-50/50 px-3 py-2 text-sm focus:ring-2 focus:ring-rose-500/10 focus:border-rose-500 transition-all font-normal"
                                    />
                                </div>

                                <div className="space-y-1">
                                    <label className="text-xs font-normal text-gray-700 ml-1">Approval Workflow</label>
                                    <select
                                        value={data.leave_approval_workflow}
                                        onChange={(e) => setData('leave_approval_workflow', e.target.value)}
                                        className="w-full rounded-lg border-gray-200 bg-gray-50/50 px-3 py-2 text-sm focus:ring-2 focus:ring-rose-500/10 focus:border-rose-500 transition-all font-normal"
                                    >
                                        <option value="single">Single Level (Direct Final Approval)</option>
                                        <option value="multi">Multi-Level (Branch Manager → Branch HR)</option>
                                    </select>
                                </div>
                            </div>
                        </div>

                        {/* Multi-Level Approval & Role Permissions Card */}
                        {data.leave_approval_workflow === 'multi' && (
                            <div className="glass-card premium-shadow rounded-lg p-5 border border-white/40 bg-white space-y-5">
                                <div className="flex items-center gap-3 pb-3 border-b border-gray-100">
                                    <div className="p-2 bg-indigo-600 text-white rounded-lg shadow-lg shadow-indigo-200">
                                        <FiShield className="h-5 w-5" />
                                    </div>
                                    <div>
                                        <h3 className="text-base font-medium text-gray-900">Multi-Level Approval Hierarchy &amp; Approver Roles</h3>
                                        <p className="text-xs text-gray-500">
                                            Configure which roles can approve Stage 1 (Manager) and Stage 2 (Branch HR) within this branch. Users also require the matching permission (<code className="text-[11px] bg-slate-100 px-1 rounded">approve-leave-manager</code> / <code className="text-[11px] bg-slate-100 px-1 rounded">approve-leave-hr</code>).
                                        </p>
                                    </div>
                                </div>

                                <div className="grid grid-cols-1 md:grid-cols-2 gap-5">
                                    {/* Level 1 Approver Roles */}
                                    <div className="p-3.5 rounded-lg bg-blue-50/50 border border-blue-100 space-y-2.5">
                                        <div>
                                            <p className="text-xs font-semibold text-blue-900">Level 1 — Manager Approver Roles</p>
                                            <p className="text-[11px] text-blue-700/80">Direct reporting manager (<code>reports_to_id</code>) OR branch users with these roles + L1 permission.</p>
                                        </div>
                                        <div className="flex flex-wrap gap-1.5">
                                            {availableRoles.map(role => {
                                                const active = (data.leave_l1_approver_roles || []).includes(role.slug);
                                                return (
                                                    <button
                                                        key={role.slug}
                                                        type="button"
                                                        onClick={() => toggleRoleInList('leave_l1_approver_roles', role.slug)}
                                                        className={`px-2.5 py-1 rounded-md text-xs font-medium border transition-all cursor-pointer ${
                                                            active
                                                                ? 'bg-blue-600 text-white border-blue-600 shadow-2xs'
                                                                : 'bg-white text-gray-600 border-gray-200 hover:border-blue-300'
                                                        }`}
                                                    >
                                                        {active ? '✓ ' : ''}{role.name}
                                                    </button>
                                                );
                                            })}
                                        </div>
                                    </div>

                                    {/* Level 2 Approver Roles */}
                                    <div className="p-3.5 rounded-lg bg-purple-50/50 border border-purple-100 space-y-2.5">
                                        <div>
                                            <p className="text-xs font-semibold text-purple-900">Level 2 — Branch HR Final Approver Roles</p>
                                            <p className="text-[11px] text-purple-700/80">Same-branch roles permitted to finalize leave requests after Manager approval.</p>
                                        </div>
                                        <div className="flex flex-wrap gap-1.5">
                                            {availableRoles.map(role => {
                                                const active = (data.leave_l2_approver_roles || []).includes(role.slug);
                                                return (
                                                    <button
                                                        key={role.slug}
                                                        type="button"
                                                        onClick={() => toggleRoleInList('leave_l2_approver_roles', role.slug)}
                                                        className={`px-2.5 py-1 rounded-md text-xs font-medium border transition-all cursor-pointer ${
                                                            active
                                                                ? 'bg-purple-600 text-white border-purple-600 shadow-2xs'
                                                                : 'bg-white text-gray-600 border-gray-200 hover:border-purple-300'
                                                        }`}
                                                    >
                                                        {active ? '✓ ' : ''}{role.name}
                                                    </button>
                                                );
                                            })}
                                        </div>
                                    </div>
                                </div>

                                <div className="grid grid-cols-1 md:grid-cols-3 gap-3 pt-1">
                                    <div className="p-3 bg-gray-50 rounded-lg border border-gray-200/70 flex items-center justify-between gap-2">
                                        <div>
                                            <p className="text-xs font-medium text-gray-800">Require Manager Before HR</p>
                                            <p className="text-[10px] text-gray-500">Block HR finalization until Level 1 approves</p>
                                        </div>
                                        <button
                                            type="button"
                                            onClick={() => setData('leave_require_manager_before_hr', !data.leave_require_manager_before_hr)}
                                            className={`relative inline-flex h-5 w-9 shrink-0 items-center rounded-full transition-colors ${data.leave_require_manager_before_hr ? 'bg-indigo-600' : 'bg-gray-200'}`}
                                        >
                                            <span className={`inline-block h-3.5 w-3.5 transform rounded-full bg-white transition-transform ${data.leave_require_manager_before_hr ? 'translate-x-4' : 'translate-x-1'}`} />
                                        </button>
                                    </div>

                                    <div className="p-3 bg-gray-50 rounded-lg border border-gray-200/70 flex items-center justify-between gap-2">
                                        <div>
                                            <p className="text-xs font-medium text-gray-800">Allow Admin Override</p>
                                            <p className="text-[10px] text-gray-500">Admins can finalize if Level 1 is pending</p>
                                        </div>
                                        <button
                                            type="button"
                                            onClick={() => setData('leave_allow_admin_override', !data.leave_allow_admin_override)}
                                            className={`relative inline-flex h-5 w-9 shrink-0 items-center rounded-full transition-colors ${data.leave_allow_admin_override ? 'bg-indigo-600' : 'bg-gray-200'}`}
                                        >
                                            <span className={`inline-block h-3.5 w-3.5 transform rounded-full bg-white transition-transform ${data.leave_allow_admin_override ? 'translate-x-4' : 'translate-x-1'}`} />
                                        </button>
                                    </div>

                                    <div className="p-3 bg-gray-50 rounded-lg border border-gray-200/70 space-y-1">
                                        <label className="text-xs font-medium text-gray-800 block">If No Direct Manager Assigned</label>
                                        <select
                                            value={data.leave_no_manager_fallback}
                                            onChange={(e) => setData('leave_no_manager_fallback', e.target.value)}
                                            className="w-full rounded-md border-gray-200 bg-white px-2.5 py-1.5 text-xs focus:border-indigo-500 focus:ring-indigo-500/20"
                                        >
                                            <option value="hr">Skip Level 1 → Route to Branch HR</option>
                                            <option value="branch_l1">Require Branch Level 1 Role</option>
                                        </select>
                                    </div>
                                </div>
                            </div>
                        )}

                        <div className="glass-card premium-shadow rounded-lg p-5 border border-white/40">
                            <div className="flex items-center gap-3 mb-5">
                                <div className="p-2 bg-amber-600 text-white rounded-lg shadow-lg shadow-amber-200">
                                    <svg className="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path strokeLinecap="round" strokeLinejoin="round" strokeWidth={2} d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z" />
                                    </svg>
                                </div>
                                <h3 className="text-lg font-normal text-gray-900 tracking-normal">Carry Forward & Balances</h3>
                            </div>

                            <div className="grid grid-cols-1 md:grid-cols-2 gap-5">
                                <div className="space-y-3">
                                    <div className="p-3 bg-gray-50/50 rounded-lg border border-gray-100 flex items-center justify-between">
                                        <label className="text-xs font-normal text-gray-700">Enable Carry Forward</label>
                                        <button
                                            type="button"
                                            onClick={() => setData('carry_forward_enabled', !data.carry_forward_enabled)}
                                            className={`relative inline-flex h-5 w-9 items-center rounded-full transition-colors focus:outline-none ${data.carry_forward_enabled ? 'bg-amber-600' : 'bg-gray-200'
                                                }`}
                                        >
                                            <span className={`inline-block h-3.5 w-3.5 transform rounded-full bg-white transition-transform ${data.carry_forward_enabled ? 'translate-x-4' : 'translate-x-1'}`} />
                                        </button>
                                    </div>

                                    {data.carry_forward_enabled && (
                                        <div className="space-y-1 animate-in fade-in slide-in-from-top-2 duration-300">
                                            <label className="text-xs font-normal text-gray-700 ml-1">Max Carry Forward (days)</label>
                                            <input
                                                type="number"
                                                min="0"
                                                value={data.max_carry_forward_days}
                                                onChange={(e) => setData('max_carry_forward_days', e.target.value)}
                                                className="w-full rounded-lg border-gray-200 bg-gray-50/50 px-3 py-2 text-sm focus:ring-2 focus:ring-amber-500/10 focus:border-amber-500 transition-all font-normal"
                                            />
                                        </div>
                                    )}
                                </div>

                                <div className="space-y-3">
                                    <div className="p-3 bg-gray-50/50 rounded-lg border border-gray-100 flex items-center justify-between">
                                        <label className="text-xs font-normal text-gray-700">Allow Negative Balance</label>
                                        <button
                                            type="button"
                                            onClick={() => setData('negative_balance_allowed', !data.negative_balance_allowed)}
                                            className={`relative inline-flex h-5 w-9 items-center rounded-full transition-colors focus:outline-none ${data.negative_balance_allowed ? 'bg-rose-600' : 'bg-gray-200'
                                                }`}
                                        >
                                            <span className={`inline-block h-3.5 w-3.5 transform rounded-full bg-white transition-transform ${data.negative_balance_allowed ? 'translate-x-4' : 'translate-x-1'}`} />
                                        </button>
                                    </div>

                                    <div className="p-3 bg-gray-50/50 rounded-lg border border-gray-100 flex items-center justify-between">
                                        <label className="text-xs font-normal text-gray-700">Probation Eligibility</label>
                                        <button
                                            type="button"
                                            onClick={() => setData('probation_leave_eligibility', !data.probation_leave_eligibility)}
                                            className={`relative inline-flex h-5 w-9 items-center rounded-full transition-colors focus:outline-none ${data.probation_leave_eligibility ? 'bg-emerald-600' : 'bg-gray-200'
                                                }`}
                                        >
                                            <span className={`inline-block h-3.5 w-3.5 transform rounded-full bg-white transition-transform ${data.probation_leave_eligibility ? 'translate-x-4' : 'translate-x-1'}`} />
                                        </button>
                                    </div>

                                    <div className="p-3 bg-indigo-50/60 rounded-lg border border-indigo-100 flex items-center justify-between">
                                        <div>
                                            <label className="text-xs font-normal text-indigo-700 block">Enable Leave Attachment</label>
                                            <span className="text-[10px] text-indigo-400 font-normal">Allow document attachments on leave requests</span>
                                        </div>
                                        <button
                                            type="button"
                                            onClick={() => setData('enable_leave_attachment', !data.enable_leave_attachment)}
                                            className={`relative inline-flex h-5 w-9 items-center rounded-full transition-colors focus:outline-none ${data.enable_leave_attachment ? 'bg-indigo-600' : 'bg-gray-200'
                                                }`}
                                        >
                                            <span className={`inline-block h-3.5 w-3.5 transform rounded-full bg-white transition-transform ${data.enable_leave_attachment ? 'translate-x-4' : 'translate-x-1'}`} />
                                        </button>
                                    </div>

                                    {/* Attachment Configuration — shown when enabled */}
                                    {data.enable_leave_attachment && (
                                        <div className="p-4 bg-indigo-50/40 rounded-lg border border-indigo-100 space-y-4">
                                            <p className="text-[10px] font-normal text-indigo-600 uppercase tracking-wider">Attachment Configuration</p>

                                            <div className="grid grid-cols-1 md:grid-cols-2 gap-4">
                                                <div className="space-y-1">
                                                    <label className="text-xs font-normal text-gray-700 ml-1">Max File Size (MB)</label>
                                                    <input
                                                        type="number"
                                                        min="1"
                                                        max="100"
                                                        value={data.attachment_max_size_mb}
                                                        onChange={(e) => setData('attachment_max_size_mb', parseInt(e.target.value) || 5)}
                                                        className="w-full rounded-lg border-gray-200 bg-white px-3 py-2 text-sm focus:ring-2 focus:ring-indigo-500/10 focus:border-indigo-500 transition-all font-normal"
                                                    />
                                                    <p className="text-[10px] text-gray-400 ml-1">Maximum single file size allowed</p>
                                                </div>

                                                <div className="space-y-1">
                                                    <label className="text-xs font-normal text-gray-700 ml-1">Allowed File Types</label>
                                                    <input
                                                        type="text"
                                                        value={data.attachment_allowed_types}
                                                        onChange={(e) => setData('attachment_allowed_types', e.target.value)}
                                                        className="w-full rounded-lg border-gray-200 bg-white px-3 py-2 text-sm focus:ring-2 focus:ring-indigo-500/10 focus:border-indigo-500 transition-all font-normal"
                                                        placeholder="pdf,jpg,jpeg,png,doc,docx"
                                                    />
                                                    <p className="text-[10px] text-gray-400 ml-1">Comma-separated extensions (e.g. pdf,jpg,png)</p>
                                                </div>
                                            </div>

                                            <div className="flex flex-wrap gap-2">
                                                {data.attachment_allowed_types.split(',').map(ext => ext.trim()).filter(Boolean).map(ext => (
                                                    <span key={ext} className="px-2 py-0.5 bg-indigo-100 text-indigo-700 rounded-full text-[10px] font-normal uppercase">.{ext}</span>
                                                ))}
                                            </div>
                                        </div>
                                    )}
                                </div>
                            </div>
                        </div>
                    </div>

                    {/* Sidebar */}
                    <div className="space-y-5">
                        <div className="bg-gradient-to-br from-rose-600 to-orange-600 rounded-lg p-5 text-white shadow-xl shadow-rose-200 relative overflow-hidden">
                            <div className="absolute -right-8 -top-8 w-24 h-24 bg-white/10 rounded-full blur-xl"></div>
                            <h4 className="text-sm font-normal tracking-normal mb-2 relative z-10">Policy Tip</h4>
                            <p className="text-xs text-rose-50 leading-relaxed font-normal relative z-10">
                                Restricting leave during probation helps ensure new hires are fully integrated before taking time off.
                            </p>
                        </div>

                        <div className="pt-2">
                            <button
                                type="submit"
                                disabled={processing}
                                className="w-full px-5 py-2.5 bg-rose-600 hover:bg-rose-500 text-white text-sm font-normal rounded-lg transition-all shadow-lg shadow-rose-900/10 active:scale-95 disabled:opacity-50 flex items-center justify-center gap-2"
                            >
                                {processing ? 'Saving...' : 'Save Configuration'}
                            </button>
                        </div>
                    </div>
                </div>
            </form>
        </SettingsLayout>
    );
}
