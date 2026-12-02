import React from 'react';
import { FaPlus, FaTrash, FaCoins, FaMinusCircle } from 'react-icons/fa';

/**
 * Shared modern editor for dynamic Salary Posting Allowances & Deductions.
 * Supports template quick-add chips, Flat vs % of Basic toggle, and live monetary preview.
 */
export default function DynamicSalaryComponentsEditor({
    type = 'allowance',
    items = [],
    onChange,
    salaryComponents = [],
    basicSalary = 0,
    currencySymbol = '$',
    formatCurrency,
}) {
    const isAllowance = type === 'allowance';
    const presets = salaryComponents.filter((c) => c.type === type);
    const basic = parseFloat(basicSalary) || 0;

    const accent = isAllowance
        ? {
            badgeBg: 'bg-emerald-50 text-emerald-700 border-emerald-200',
            chipActive: 'bg-emerald-50 hover:bg-emerald-100 text-emerald-700 border-emerald-200',
            dot: 'bg-emerald-500',
            btn: 'bg-emerald-600 hover:bg-emerald-700 text-white',
            subtotalText: 'text-emerald-700',
            icon: <FaCoins className="w-3.5 h-3.5 text-emerald-600" />,
            title: 'Allowances & Additions',
            emptyTitle: 'No allowances added',
            emptyHint: 'Click a template pill above or add a custom allowance.',
            addLabel: 'Add Custom Allowance',
            namePlaceholder: 'e.g. Housing Allowance',
        }
        : {
            badgeBg: 'bg-rose-50 text-rose-700 border-rose-200',
            chipActive: 'bg-rose-50 hover:bg-rose-100 text-rose-700 border-rose-200',
            dot: 'bg-rose-500',
            btn: 'bg-rose-600 hover:bg-rose-700 text-white',
            subtotalText: 'text-rose-700',
            icon: <FaMinusCircle className="w-3.5 h-3.5 text-rose-600" />,
            title: 'Deductions & Recoveries',
            emptyTitle: 'No deductions added',
            emptyHint: 'Click a template pill above or add a custom deduction.',
            addLabel: 'Add Custom Deduction',
            namePlaceholder: 'e.g. Late Penalty / Deduction',
        };

    const usedNames = new Set(items.map((item) => (item.name || '').trim().toLowerCase()).filter(Boolean));
    const totalAmount = items.reduce((sum, item) => sum + (parseFloat(item.amount) || 0), 0);

    const applyCalculation = (row, nextField, nextValue) => {
        const updated = { ...row, [nextField]: nextValue };
        if (updated.value_type === 'percentage') {
            const pct = parseFloat(updated.percentage) || 0;
            updated.amount = ((basic * pct) / 100).toFixed(2);
        }
        return updated;
    };

    const handleAddCustom = () => {
        onChange([...items, { name: '', amount: '', value_type: 'flat', percentage: '' }]);
    };

    const handleQuickAddPreset = (comp) => {
        const valueType = comp.value_type || 'flat';
        const def = parseFloat(comp.default_amount) || 0;
        const calculatedAmount = valueType === 'percentage' ? ((basic * def) / 100).toFixed(2) : def.toString();
        onChange([
            ...items,
            {
                name: comp.name,
                value_type: valueType,
                percentage: valueType === 'percentage' ? def.toString() : '',
                amount: calculatedAmount,
            },
        ]);
    };

    const handleSelectPreset = (index, val) => {
        const next = [...items];
        if (val === 'custom' || val === '') {
            next[index] = { ...next[index], name: '', value_type: 'flat', percentage: '', amount: '' };
        } else {
            const comp = presets.find((c) => c.name === val);
            if (comp) {
                const valueType = comp.value_type || 'flat';
                const def = parseFloat(comp.default_amount) || 0;
                next[index] = {
                    name: comp.name,
                    value_type: valueType,
                    percentage: valueType === 'percentage' ? def.toString() : '',
                    amount: valueType === 'percentage' ? ((basic * def) / 100).toFixed(2) : def.toString(),
                };
            }
        }
        onChange(next);
    };

    const handleFieldChange = (index, field, value) => {
        const next = [...items];
        next[index] = applyCalculation(next[index], field, value);
        onChange(next);
    };

    const handleRemove = (index) => {
        onChange(items.filter((_, i) => i !== index));
    };

    return (
        <div className="space-y-4 pt-5 border-t border-slate-100">
            {/* Section Header */}
            <div className="flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                <div className="flex items-center gap-2.5">
                    <div className={`w-7 h-7 rounded-lg border flex items-center justify-center ${accent.badgeBg}`}>
                        {accent.icon}
                    </div>
                    <div>
                        <h4 className="text-xs font-semibold text-slate-800">{accent.title}</h4>
                        <p className="text-[11px] text-slate-400">
                            {items.length} item{items.length === 1 ? '' : 's'} · Subtotal:{' '}
                            <span className={`font-semibold tabular-nums ${accent.subtotalText}`}>
                                {isAllowance ? '+' : '-'}{formatCurrency(totalAmount)}
                            </span>
                        </p>
                    </div>
                </div>

                <button
                    type="button"
                    onClick={handleAddCustom}
                    className={`inline-flex items-center justify-center gap-1.5 px-3 py-1.5 rounded-lg text-xs font-medium border transition-colors cursor-pointer ${accent.chipActive}`}
                >
                    <FaPlus size={10} />
                    <span>{accent.addLabel}</span>
                </button>
            </div>

            {/* Quick-Add Presets from SalaryComponents */}
            {presets.length > 0 && (
                <div className="flex flex-wrap items-center gap-1.5 bg-slate-50/70 px-3 py-2 rounded-lg border border-slate-100">
                    <span className="text-[11px] font-medium text-slate-400 mr-1">Quick Add:</span>
                    {presets.map((comp) => {
                        const alreadyAdded = usedNames.has((comp.name || '').trim().toLowerCase());
                        return (
                            <button
                                key={comp.id}
                                type="button"
                                disabled={alreadyAdded}
                                onClick={() => handleQuickAddPreset(comp)}
                                className={`px-2.5 py-1 rounded-md text-[11px] font-medium border transition-all ${
                                    alreadyAdded
                                        ? 'bg-slate-100 text-slate-400 border-slate-200 cursor-not-allowed line-through'
                                        : 'bg-white text-slate-700 border-slate-200 hover:border-indigo-300 hover:text-indigo-700 shadow-2xs cursor-pointer'
                                }`}
                            >
                                + {comp.name}
                                {comp.default_amount ? (
                                    <span className="ml-1 text-slate-400">
                                        ({comp.value_type === 'percentage' ? `${comp.default_amount}%` : `${currencySymbol}${comp.default_amount}`})
                                    </span>
                                ) : null}
                            </button>
                        );
                    })}
                </div>
            )}

            {/* Dynamic Rows */}
            {items.length > 0 ? (
                <div className="space-y-2.5">
                    {items.map((item, i) => {
                        const isPct = item.value_type === 'percentage';
                        const computedAmount = isPct
                            ? (basic * (parseFloat(item.percentage) || 0)) / 100
                            : (parseFloat(item.amount) || 0);

                        return (
                            <div
                                key={i}
                                className="grid grid-cols-1 md:grid-cols-12 gap-2.5 items-center p-3 bg-slate-50/60 hover:bg-slate-50 rounded-xl border border-slate-200/80 transition-colors"
                            >
                                {/* Preset Picker */}
                                <div className="md:col-span-3">
                                    <select
                                        className="w-full px-3 py-2 bg-white border border-slate-200 rounded-lg text-xs text-slate-700 outline-none focus:ring-2 focus:ring-indigo-500/15 focus:border-indigo-400"
                                        onChange={(e) => handleSelectPreset(i, e.target.value)}
                                        value={presets.some((c) => c.name === item.name) ? item.name : (item.name ? 'custom' : '')}
                                    >
                                        <option value="">Select preset…</option>
                                        {presets.map((c) => (
                                            <option key={c.id} value={c.name}>{c.name}</option>
                                        ))}
                                        <option value="custom">Custom entry</option>
                                    </select>
                                </div>

                                {/* Name Input */}
                                <div className="md:col-span-4">
                                    <input
                                        type="text"
                                        placeholder={accent.namePlaceholder}
                                        className="w-full px-3 py-2 bg-white border border-slate-200 rounded-lg text-xs text-slate-800 placeholder-slate-400 outline-none focus:ring-2 focus:ring-indigo-500/15 focus:border-indigo-400"
                                        value={item.name}
                                        onChange={(e) => handleFieldChange(i, 'name', e.target.value)}
                                    />
                                </div>

                                {/* Value Type Segmented Toggle + Amount Input */}
                                <div className="md:col-span-4 flex items-center gap-2">
                                    <div className="inline-flex rounded-lg border border-slate-200 bg-white p-0.5 shrink-0">
                                        <button
                                            type="button"
                                            onClick={() => handleFieldChange(i, 'value_type', 'flat')}
                                            className={`px-2 py-1 text-[11px] font-medium rounded-md transition-colors cursor-pointer ${
                                                !isPct ? 'bg-slate-800 text-white' : 'text-slate-500 hover:text-slate-800'
                                            }`}
                                        >
                                            {currencySymbol}
                                        </button>
                                        <button
                                            type="button"
                                            onClick={() => handleFieldChange(i, 'value_type', 'percentage')}
                                            className={`px-2 py-1 text-[11px] font-medium rounded-md transition-colors cursor-pointer ${
                                                isPct ? 'bg-slate-800 text-white' : 'text-slate-500 hover:text-slate-800'
                                            }`}
                                        >
                                            %
                                        </button>
                                    </div>

                                    <div className="relative flex-1 min-w-0">
                                        <input
                                            type="number"
                                            step="0.01"
                                            min="0"
                                            placeholder="0.00"
                                            className="w-full px-3 py-2 bg-white border border-slate-200 rounded-lg text-xs font-medium text-slate-800 tabular-nums text-right outline-none focus:ring-2 focus:ring-indigo-500/15 focus:border-indigo-400"
                                            value={isPct ? item.percentage : item.amount}
                                            onChange={(e) => handleFieldChange(i, isPct ? 'percentage' : 'amount', e.target.value)}
                                        />
                                    </div>

                                    {isPct && (
                                        <span className="text-[11px] font-semibold text-indigo-600 bg-indigo-50 border border-indigo-100 px-2 py-1 rounded-md whitespace-nowrap tabular-nums">
                                            = {formatCurrency(computedAmount)}
                                        </span>
                                    )}
                                </div>

                                {/* Delete Row */}
                                <div className="md:col-span-1 flex items-center justify-end">
                                    <button
                                        type="button"
                                        onClick={() => handleRemove(i)}
                                        title="Remove item"
                                        className="p-2 text-slate-400 hover:text-rose-600 hover:bg-rose-50 rounded-lg transition-colors cursor-pointer"
                                    >
                                        <FaTrash size={12} />
                                    </button>
                                </div>
                            </div>
                        );
                    })}
                </div>
            ) : (
                <div className="text-center py-5 px-4 border border-dashed border-slate-200 rounded-xl bg-slate-50/40">
                    <p className="text-xs font-medium text-slate-500">{accent.emptyTitle}</p>
                    <p className="text-[11px] text-slate-400 mt-0.5">{accent.emptyHint}</p>
                </div>
            )}
        </div>
    );
}
