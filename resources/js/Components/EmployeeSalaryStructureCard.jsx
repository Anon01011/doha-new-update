import React from 'react';
import { FiPlus, FiTrash2, FiLayers } from 'react-icons/fi';

/**
 * Shared dynamic salary structure builder for Employee Create & Edit screens.
 * Displays live percentage-to-currency preview and summary totals.
 */
export default function EmployeeSalaryStructureCard({
    items = [],
    salaryComponents = [],
    basicSalary = 0,
    currency = 'QAR',
    currencySymbol = 'QAR',
    canEdit = true,
    onAdd,
    onRemove,
    onUpdate,
    salarySummary = null,
}) {
    const basic = parseFloat(basicSalary) || 0;
    const addedIds = new Set(items.map((item) => String(item.component_id || '')));

    const quickAddComponent = (comp) => {
        if (!canEdit || addedIds.has(String(comp.id))) return;
        onAdd({
            component_id: comp.id,
            name: comp.name,
            type: comp.type,
            value_type: comp.value_type || 'flat',
            amount: comp.default_amount || 0,
        });
    };

    return (
        <div className="mt-8 pt-6 border-t border-slate-100 space-y-4">
            <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                <div className="flex items-center gap-2.5">
                    <div className="p-2 bg-indigo-50 text-indigo-600 rounded-lg border border-indigo-100">
                        <FiLayers className="w-4 h-4" />
                    </div>
                    <div>
                        <h4 className="text-xs font-bold text-slate-900 uppercase tracking-wider">Salary Components Breakup</h4>
                        <p className="text-xs text-slate-500">Dynamic allowances (HRA, Transport, etc.) &amp; fixed deductions</p>
                    </div>
                </div>
                {canEdit && (
                    <button
                        type="button"
                        onClick={() => onAdd()}
                        className="inline-flex items-center gap-1.5 px-3.5 py-2 bg-indigo-600 hover:bg-indigo-700 text-white rounded-xl text-xs font-semibold transition-colors shadow-xs cursor-pointer"
                    >
                        <FiPlus className="w-3.5 h-3.5" />
                        <span>Add Component</span>
                    </button>
                )}
            </div>

            {/* Quick-Add Component Templates */}
            {canEdit && salaryComponents.length > 0 && (
                <div className="flex flex-wrap items-center gap-1.5 bg-slate-50 px-3.5 py-2.5 rounded-xl border border-slate-200/70">
                    <span className="text-[11px] font-semibold text-slate-500 mr-1">Available Templates:</span>
                    {salaryComponents.map((comp) => {
                        const used = addedIds.has(String(comp.id));
                        const isAllowance = comp.type === 'allowance' || comp.type === 'earning';
                        return (
                            <button
                                key={comp.id}
                                type="button"
                                disabled={used}
                                onClick={() => quickAddComponent(comp)}
                                className={`inline-flex items-center gap-1 px-2.5 py-1 rounded-lg text-[11px] font-medium border transition-all ${
                                    used
                                        ? 'bg-slate-100 text-slate-400 border-slate-200 line-through cursor-not-allowed'
                                        : isAllowance
                                            ? 'bg-white text-emerald-700 border-emerald-200 hover:bg-emerald-50 cursor-pointer'
                                            : 'bg-white text-rose-700 border-rose-200 hover:bg-rose-50 cursor-pointer'
                                }`}
                            >
                                <span>+ {comp.name}</span>
                                <span className="text-[10px] opacity-75">
                                    ({comp.value_type === 'percentage' ? `${comp.default_amount || 0}%` : `${currencySymbol} ${comp.default_amount || 0}`})
                                </span>
                            </button>
                        );
                    })}
                </div>
            )}

            {/* Dynamic Rows */}
            <div className="space-y-2.5">
                {items.map((item, index) => {
                    const comp = salaryComponents.find((c) => String(c.id) === String(item.component_id));
                    const compType = item.type || comp?.type || 'allowance';
                    const isAllowance = compType === 'allowance' || compType === 'earning';
                    const isPct = item.value_type === 'percentage';
                    const rawVal = parseFloat(item.amount) || 0;
                    const monthlyImpact = isPct ? (basic * rawVal) / 100 : rawVal;

                    return (
                        <div
                            key={index}
                            className="flex flex-wrap sm:flex-nowrap items-center gap-2.5 p-3 bg-slate-50/70 hover:bg-slate-50 rounded-xl border border-slate-200/80 transition-colors"
                        >
                            {/* Type indicator pill */}
                            {item.component_id ? (
                                <span
                                    className={`px-2 py-1 rounded-md text-[10px] font-bold uppercase tracking-wide shrink-0 border ${
                                        isAllowance
                                            ? 'bg-emerald-50 text-emerald-700 border-emerald-200'
                                            : 'bg-rose-50 text-rose-700 border-rose-200'
                                    }`}
                                >
                                    {isAllowance ? '+ Earn' : '- Deduct'}
                                </span>
                            ) : (
                                <span className="px-2 py-1 rounded-md text-[10px] font-semibold bg-slate-100 text-slate-500 border border-slate-200 shrink-0">
                                    New
                                </span>
                            )}

                            {/* Component Dropdown */}
                            <div className="flex-1 min-w-[180px]">
                                <select
                                    className="w-full px-3 py-2 rounded-lg border border-slate-200 bg-white text-xs font-medium text-slate-800 disabled:bg-slate-100"
                                    value={item.component_id}
                                    onChange={(e) => onUpdate(index, 'component_id', e.target.value)}
                                    disabled={!canEdit}
                                    required
                                >
                                    <option value="">Select Component…</option>
                                    {salaryComponents.map((c) => (
                                        <option key={c.id} value={c.id}>
                                            {c.name} ({c.type === 'allowance' ? 'Allowance' : 'Deduction'})
                                        </option>
                                    ))}
                                </select>
                            </div>

                            {/* Flat / % Selector */}
                            <div className="w-32 shrink-0">
                                <select
                                    className="w-full px-2.5 py-2 rounded-lg border border-slate-200 bg-white text-xs font-medium text-slate-700 disabled:bg-slate-100"
                                    value={item.value_type || 'flat'}
                                    onChange={(e) => onUpdate(index, 'value_type', e.target.value)}
                                    disabled={!canEdit}
                                >
                                    <option value="flat">Flat ({currency})</option>
                                    <option value="percentage">% of Basic</option>
                                </select>
                            </div>

                            {/* Value Input */}
                            <div className="w-32 relative shrink-0">
                                <input
                                    type="number"
                                    step="0.01"
                                    min="0"
                                    className="w-full px-3 py-2 rounded-lg border border-slate-200 bg-white text-xs font-semibold text-right tabular-nums disabled:bg-slate-100"
                                    value={item.amount}
                                    onChange={(e) => onUpdate(index, 'amount', e.target.value)}
                                    placeholder="0.00"
                                    disabled={!canEdit}
                                    required
                                />
                            </div>

                            {/* Live Converted Monthly Preview */}
                            <div className="w-28 text-right shrink-0">
                                <span
                                    className={`inline-block text-xs font-semibold tabular-nums px-2 py-1 rounded-md border ${
                                        isAllowance
                                            ? 'bg-emerald-50/70 text-emerald-700 border-emerald-100'
                                            : 'bg-rose-50/70 text-rose-700 border-rose-100'
                                    }`}
                                >
                                    {isAllowance ? '+' : '-'}{currencySymbol} {monthlyImpact.toFixed(2)}
                                </span>
                            </div>

                            {canEdit && (
                                <button
                                    type="button"
                                    onClick={() => onRemove(index)}
                                    className="p-2 text-slate-400 hover:text-rose-600 hover:bg-rose-50 rounded-lg transition-colors cursor-pointer shrink-0"
                                    title="Remove Component"
                                >
                                    <FiTrash2 className="w-4 h-4" />
                                </button>
                            )}
                        </div>
                    );
                })}

                {items.length === 0 && (
                    <div className="text-center py-6 border-2 border-dashed border-slate-200 rounded-xl bg-slate-50/30">
                        <p className="text-xs font-medium text-slate-500">No additional allowances or deductions configured.</p>
                        <p className="text-[11px] text-slate-400 mt-0.5">Select from Available Templates above or click Add Component.</p>
                    </div>
                )}
            </div>

            {/* Live Monthly Breakdown Footer */}
            {salarySummary && (
                <div className="grid grid-cols-2 sm:grid-cols-4 gap-3 pt-4 border-t border-slate-100">
                    <div className="p-3 rounded-xl bg-slate-50 border border-slate-200/70">
                        <p className="text-[10px] font-semibold uppercase tracking-wide text-slate-400">Basic Salary</p>
                        <p className="text-sm font-bold text-slate-800 tabular-nums mt-0.5">{currencySymbol} {salarySummary.basic.toFixed(2)}</p>
                    </div>
                    <div className="p-3 rounded-xl bg-emerald-50/70 border border-emerald-200/70">
                        <p className="text-[10px] font-semibold uppercase tracking-wide text-emerald-700">Total Allowances</p>
                        <p className="text-sm font-bold text-emerald-700 tabular-nums mt-0.5">+{currencySymbol} {salarySummary.allowances.toFixed(2)}</p>
                    </div>
                    <div className="p-3 rounded-xl bg-rose-50/70 border border-rose-200/70">
                        <p className="text-[10px] font-semibold uppercase tracking-wide text-rose-700">Total Deductions</p>
                        <p className="text-sm font-bold text-rose-700 tabular-nums mt-0.5">-{currencySymbol} {salarySummary.deductions.toFixed(2)}</p>
                    </div>
                    <div className="p-3 rounded-xl bg-slate-900 text-white">
                        <p className="text-[10px] font-semibold uppercase tracking-wide text-slate-300">Estimated Net Pay</p>
                        <p className="text-sm font-bold text-white tabular-nums mt-0.5">{currencySymbol} {salarySummary.net.toFixed(2)}</p>
                    </div>
                </div>
            )}
        </div>
    );
}
