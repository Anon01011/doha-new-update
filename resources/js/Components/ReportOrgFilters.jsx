import React, { useEffect, useMemo } from 'react';
import MultiCheckboxSelect from '@/Components/MultiCheckboxSelect';

/**
 * Normalize scalar, comma-separated string, or array filter values into string IDs.
 */
export function normalizeFilterArray(value) {
    if (!value) return [];
    if (Array.isArray(value)) {
        return Array.from(new Set(value.map(String).map(s => s.trim()).filter(Boolean)));
    }
    if (typeof value === 'string') {
        return Array.from(new Set(value.split(',').map(s => s.trim()).filter(Boolean)));
    }
    return [String(value)];
}

/**
 * Append filter object (supporting array[] and scalar keys) to URLSearchParams.
 */
export function appendReportFilterParams(params, filterObj = {}) {
    Object.entries(filterObj).forEach(([key, value]) => {
        if (value === undefined || value === null) return;
        if (Array.isArray(value)) {
            value.forEach((v) => {
                if (v !== undefined && v !== null && String(v) !== '') {
                    params.append(`${key}[]`, String(v));
                }
            });
        } else if (String(value) !== '') {
            params.append(key, String(value));
        }
    });
    return params;
}

/**
 * Extract all assigned company/branch IDs (primary + multi-branch pivot) for an employee.
 */
export function getEmployeeCompanyIds(emp) {
    if (!emp) return [];
    const ids = [];
    if (emp.company_id !== null && emp.company_id !== undefined && emp.company_id !== '') {
        ids.push(String(emp.company_id));
    }
    if (Array.isArray(emp.company_ids)) {
        emp.company_ids.forEach((id) => {
            if (id !== null && id !== undefined && id !== '') {
                ids.push(String(id));
            }
        });
    }
    return Array.from(new Set(ids));
}

/**
 * Extract all assigned department IDs (primary + multi-department pivot) for an employee.
 */
export function getEmployeeDepartmentIds(emp) {
    if (!emp) return [];
    const ids = [];
    if (emp.department_id !== null && emp.department_id !== undefined && emp.department_id !== '') {
        ids.push(String(emp.department_id));
    }
    if (Array.isArray(emp.department_ids)) {
        emp.department_ids.forEach((id) => {
            if (id !== null && id !== undefined && id !== '') {
                ids.push(String(id));
            }
        });
    }
    return Array.from(new Set(ids));
}

/**
 * Compute cascading Department and Employee options from multi-select Branch and Department filters,
 * automatically pruning stale department/employee selections when parent filters narrow or yield 0 matches.
 */
export function useOrgCascadingFilters({
    filters,
    setFilters,
    companies = [],
    departments = [],
    employees = [],
}) {
    const selectedCompanyIds = useMemo(() => normalizeFilterArray(filters.company_id), [filters.company_id]);
    const selectedDepartmentIds = useMemo(() => normalizeFilterArray(filters.department_id), [filters.department_id]);
    const selectedEmployeeIds = useMemo(() => normalizeFilterArray(filters.employee_id), [filters.employee_id]);

    const companyNameMap = useMemo(() => {
        const map = {};
        (companies || []).forEach((c) => {
            map[String(c.id)] = c.name;
        });
        return map;
    }, [companies]);

    const filterDepartmentsForCompanies = (companyIds) => {
        const list = Array.isArray(departments) ? departments : [];
        if (!companyIds || companyIds.length === 0) {
            return list;
        }
        const set = new Set(companyIds.map(String));
        return list.filter((d) => set.has(String(d.company_id)));
    };

    const filterEmployeesForOrg = (companyIds, departmentIds) => {
        const list = Array.isArray(employees) ? employees : [];
        const hasCompanyFilter = Array.isArray(companyIds) && companyIds.length > 0;
        const hasDeptFilter = Array.isArray(departmentIds) && departmentIds.length > 0;
        const companySet = new Set((companyIds || []).map(String));
        const deptSet = new Set((departmentIds || []).map(String));

        return list.filter((emp) => {
            const matchesCompany = !hasCompanyFilter || getEmployeeCompanyIds(emp).some((cid) => companySet.has(cid));
            const matchesDept = !hasDeptFilter || getEmployeeDepartmentIds(emp).some((did) => deptSet.has(did));
            return matchesCompany && matchesDept;
        });
    };

    const filteredDepartments = useMemo(
        () => filterDepartmentsForCompanies(selectedCompanyIds),
        [departments, selectedCompanyIds]
    );

    const filteredEmployees = useMemo(
        () => filterEmployeesForOrg(selectedCompanyIds, selectedDepartmentIds),
        [employees, selectedCompanyIds, selectedDepartmentIds]
    );

    // Keep state consistent if props change after filter navigation or reload
    useEffect(() => {
        const allowedDeptIds = new Set(filteredDepartments.map((d) => String(d.id)));
        const validDepts = selectedDepartmentIds.filter((id) => allowedDeptIds.has(id));

        const allowedEmpsForValidDepts = filterEmployeesForOrg(selectedCompanyIds, validDepts);
        const allowedEmpIds = new Set(allowedEmpsForValidDepts.map((e) => String(e.id)));
        const validEmps = selectedEmployeeIds.filter((id) => allowedEmpIds.has(id));

        if (validDepts.length !== selectedDepartmentIds.length || validEmps.length !== selectedEmployeeIds.length) {
            setFilters((prev) => ({
                ...prev,
                department_id: validDepts,
                employee_id: validEmps,
            }));
        }
    }, [filteredDepartments, filteredEmployees]);

    const handleCompaniesChange = (nextCompanies) => {
        const nextCompIds = normalizeFilterArray(nextCompanies);
        const nextAllowedDepts = new Set(filterDepartmentsForCompanies(nextCompIds).map((d) => String(d.id)));
        const nextDeptIds = selectedDepartmentIds.filter((id) => nextAllowedDepts.has(id));
        const nextAllowedEmps = new Set(filterEmployeesForOrg(nextCompIds, nextDeptIds).map((e) => String(e.id)));
        const nextEmpIds = selectedEmployeeIds.filter((id) => nextAllowedEmps.has(id));

        setFilters((prev) => ({
            ...prev,
            company_id: nextCompIds,
            department_id: nextDeptIds,
            employee_id: nextEmpIds,
        }));
    };

    const handleDepartmentsChange = (nextDepartments) => {
        const nextDeptIds = normalizeFilterArray(nextDepartments);
        const nextAllowedEmps = new Set(filterEmployeesForOrg(selectedCompanyIds, nextDeptIds).map((e) => String(e.id)));
        const nextEmpIds = selectedEmployeeIds.filter((id) => nextAllowedEmps.has(id));

        setFilters((prev) => ({
            ...prev,
            department_id: nextDeptIds,
            employee_id: nextEmpIds,
        }));
    };

    const handleEmployeesChange = (nextEmployees) => {
        setFilters((prev) => ({
            ...prev,
            employee_id: normalizeFilterArray(nextEmployees),
        }));
    };

    const companyOptions = useMemo(
        () => (companies || []).map((c) => ({ value: String(c.id), label: c.name })),
        [companies]
    );

    const showBranchSuffix = (companies || []).length > 1;
    const departmentOptions = useMemo(
        () => filteredDepartments.map((d) => {
            const branchName = d.company?.name || companyNameMap[String(d.company_id)];
            return {
                value: String(d.id),
                label: showBranchSuffix && branchName ? `${d.name} (${branchName})` : d.name,
            };
        }),
        [filteredDepartments, showBranchSuffix, companyNameMap]
    );

    const employeeOptions = useMemo(
        () => filteredEmployees.map((emp) => ({
            value: String(emp.id),
            label: emp.employee_code ? `${emp.name} (${emp.employee_code})` : emp.name,
        })),
        [filteredEmployees]
    );

    return {
        companyOptions,
        departmentOptions,
        employeeOptions,
        filteredDepartments,
        filteredEmployees,
        handleCompaniesChange,
        handleDepartmentsChange,
        handleEmployeesChange,
    };
}

/**
 * Shared Branch / Department / Employee multi-select controls for Report toolbars.
 * Renders directly as grid cells so it fits seamlessly inside each report's filter grid.
 */
export default function ReportOrgFilters({
    filters,
    setFilters,
    companies = [],
    departments = [],
    employees = [],
    branchLabel = 'Branch',
    departmentLabel = 'Department',
    employeeLabel = 'Employee',
    showBranch = true,
    showDepartment = true,
    showEmployee = true,
    compactLabel = false,
}) {
    const {
        companyOptions,
        departmentOptions,
        employeeOptions,
        handleCompaniesChange,
        handleDepartmentsChange,
        handleEmployeesChange,
    } = useOrgCascadingFilters({ filters, setFilters, companies, departments, employees });

    const labelClass = compactLabel
        ? 'block text-[11px] font-medium text-slate-500 uppercase tracking-normal ml-1'
        : 'block text-xs font-normal text-slate-500 uppercase tracking-normal ml-1';

    return (
        <>
            {showBranch && companies.length > 0 && (
                <div className="space-y-2">
                    <label className={labelClass}>{branchLabel}</label>
                    <MultiCheckboxSelect
                        value={filters.company_id || []}
                        options={companyOptions}
                        onChange={handleCompaniesChange}
                        placeholder="All Branches"
                        searchPlaceholder="Search branches..."
                        emptyPlaceholder="No Branches"
                        emptyMessage="No branches available."
                    />
                </div>
            )}

            {showDepartment && (
                <div className="space-y-2">
                    <label className={labelClass}>{departmentLabel}</label>
                    <MultiCheckboxSelect
                        value={filters.department_id || []}
                        options={departmentOptions}
                        onChange={handleDepartmentsChange}
                        placeholder="All Departments"
                        searchPlaceholder="Search departments..."
                        emptyPlaceholder="No Departments"
                        emptyMessage="No departments found for selected branch(es)."
                    />
                </div>
            )}

            {showEmployee && (
                <div className="space-y-2">
                    <label className={labelClass}>{employeeLabel}</label>
                    <MultiCheckboxSelect
                        value={filters.employee_id || []}
                        options={employeeOptions}
                        onChange={handleEmployeesChange}
                        placeholder="All Employees"
                        searchPlaceholder="Search employees..."
                        emptyPlaceholder="No Matching Employees"
                        emptyMessage="No employees found for selected branch & department."
                    />
                </div>
            )}
        </>
    );
}
