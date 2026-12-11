<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class Setting extends Model
{
    protected $fillable = [
        'key',
        'value',
        'category',
        'type',
        'company_id',
        'department_id',
        'description',
        'is_public',
    ];

    protected $casts = [
        'is_public' => 'boolean',
    ];

    /**
     * Get the company that owns the setting.
     */
    public function company()
    {
        return $this->belongsTo(Company::class);
    }

    /**
     * Get the department that owns the setting.
     */
    public function department()
    {
        return $this->belongsTo(Department::class);
    }

    /**
     * Scope a query to only include settings for a specific company.
     */
    public function scopeForCompany($query, $companyId)
    {
        return $query->where('company_id', $companyId);
    }

    /**
     * Scope a query to only include settings in a specific category.
     */
    public function scopeByCategory($query, $category)
    {
        return $query->where('category', $category);
    }

    /**
     * Get the typed value of the setting.
     */
    public function getValue()
    {
        return match ($this->type) {
            'number' => is_numeric($this->value) ? $this->value : 0,
            'boolean' => filter_var($this->value, FILTER_VALIDATE_BOOLEAN),
            'json' => json_decode($this->value, true),
            default => $this->value,
        };
    }

    /**
     * Set the value with automatic type handling.
     */
    public function setValue($value)
    {
        $this->value = match ($this->type) {
            'json' => json_encode($value),
            'boolean' => $value ? '1' : '0',
            default => (string) $value,
        };

        return $this;
    }

    /**
     * Check if settings table has department_id column.
     */
    protected static function hasDepartmentColumn(): bool
    {
        static $hasDeptCol = null;
        if ($hasDeptCol === null) {
            $hasDeptCol = \Illuminate\Support\Facades\Schema::hasColumn('settings', 'department_id');
        }
        return $hasDeptCol;
    }

    /**
     * Scope a query to only include global settings.
     */
    public function scopeGlobal($query)
    {
        $query->whereNull('company_id');
        if (static::hasDepartmentColumn()) {
            $query->whereNull('department_id');
        }
        return $query;
    }

    /**
     * Helper method to get a setting value by key with Department -> Company/Branch -> Global hierarchy.
     */
    public static function get($key, $default = null, $companyId = null, $departmentId = null)
    {
        $cKey = $companyId ?: '0';
        $dKey = $departmentId ?: '0';
        $cacheKey = "settings_{$cKey}_{$dKey}_{$key}";

        return Cache::remember($cacheKey, now()->addHours(24), function () use ($key, $companyId, $departmentId, $default) {
            $hasDept = static::hasDepartmentColumn();

            // 1. Department-specific setting
            if ($hasDept && $departmentId !== null) {
                $query = static::where('key', $key)->where('department_id', $departmentId);
                if ($companyId !== null) {
                    $query->where(function ($q) use ($companyId) {
                        $q->where('company_id', $companyId)->orWhereNull('company_id');
                    });
                }
                $setting = $query->first();
                if ($setting) {
                    return $setting->getValue();
                }
            }

            // 2. Company / Branch-specific setting
            if ($companyId !== null) {
                $query = static::where('key', $key)->where('company_id', $companyId);
                if ($hasDept) {
                    $query->whereNull('department_id');
                }
                $setting = $query->first();
                
                if ($setting) {
                    return $setting->getValue();
                }
            }

            // 3. Global fallback setting
            $query = static::where('key', $key)->whereNull('company_id');
            if ($hasDept) {
                $query->whereNull('department_id');
            }
            $globalSetting = $query->first();

            return $globalSetting ? $globalSetting->getValue() : $default;
        });
    }

    /**
     * Helper method to set a setting value by key for specific Company/Branch or Department.
     */
    public static function set($key, $value, $category = null, $type = 'string', $companyId = null, $departmentId = null)
    {
        $hasDept = static::hasDepartmentColumn();
        $match = [
            'key' => $key,
            'company_id' => $companyId,
        ];
        if ($hasDept) {
            $match['department_id'] = $departmentId;
        }

        $setting = static::updateOrCreate(
            $match,
            [
                'category' => $category,
                'type' => $type,
            ]
        );

        $setting->setValue($value);
        $setting->save();

        // Clear settings cache on save across all branches and scopes
        static::flushCacheForKey($key, $companyId, $departmentId);

        return $setting;
    }

    /**
     * Invalidate all cached variations for a setting key across branches and departments.
     */
    public static function flushCacheForKey($key, $companyId = null, $departmentId = null): void
    {
        Cache::forget("settings_" . ($companyId ?: '0') . "_" . ($departmentId ?: '0') . "_{$key}");
        Cache::forget("settings_0_0_{$key}");
        if ($key === 'weekend_days') {
            Cache::forget('settings_all_weekend_days');
        }

        try {
            $table = config('cache.stores.database.table', 'cache');
            if (\Illuminate\Support\Facades\Schema::hasTable($table)) {
                \Illuminate\Support\Facades\DB::table($table)
                    ->where('key', 'like', "%settings_%_{$key}")
                    ->delete();
            }
        } catch (\Throwable $e) {
        }

        try {
            $companyIds = Company::pluck('id');
            foreach ($companyIds as $cId) {
                Cache::forget("settings_{$cId}_0_{$key}");
            }
        } catch (\Throwable $e) {
        }
    }
}

