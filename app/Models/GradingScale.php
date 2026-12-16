<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Maps a percentage to a grade. Each class can have its own scale; classes without one use
 * the default scale, and if there is no scale at all the built-in standard bands apply.
 */
class GradingScale extends Model
{
    protected $fillable = ['name', 'description', 'is_default'];

    /** Used only when the database holds no scale. [grade, min %, point, is_fail] */
    private const FALLBACK = [['A+', 90, 4.0, false], ['A', 80, 3.7, false], ['B', 70, 3.0, false], ['C', 60, 2.0, false], ['D', 50, 1.0, false], ['F', 0, 0.0, true]];

    protected function casts(): array
    {
        return ['is_default' => 'boolean'];
    }

    public function bands(): HasMany
    {
        return $this->hasMany(GradeBand::class)->orderByDesc('min_percent');
    }

    public function classes(): HasMany
    {
        return $this->hasMany(SchoolClass::class);
    }

    /** The scale for a class: its own, else the default, else the built-in bands. */
    public static function forClass(?SchoolClass $class): self
    {
        $scale = $class?->grading_scale_id ? self::with('bands')->find($class->grading_scale_id) : null;

        return $scale ?? self::default();
    }

    public static function default(): self
    {
        $scale = self::with('bands')->where('is_default', true)->first()
            ?? self::with('bands')->orderBy('id')->first();

        if ($scale && $scale->bands->isNotEmpty()) {
            return $scale;
        }

        $fallback = new self(['name' => 'Standard (GPA 4.0)']);
        $fallback->setRelation('bands', collect(self::FALLBACK)->map(fn ($b) => new GradeBand([
            'grade' => $b[0], 'min_percent' => $b[1], 'grade_point' => $b[2], 'is_fail' => $b[3],
        ])));

        return $fallback;
    }

    /** True when every band has a grade point, so a GPA can be worked out. */
    public function hasPoints(): bool
    {
        return $this->bands->isNotEmpty() && $this->bands->every(fn (GradeBand $b) => $b->grade_point !== null);
    }

    /**
     * The band a percentage falls into.
     *
     * @return array{grade: string, point: ?float, fail: bool, remark: ?string}
     */
    public function grade(float $percent): array
    {
        $bands = $this->bands->sortByDesc('min_percent');
        $band = $bands->first(fn (GradeBand $b) => $percent + 0.00001 >= $b->min_percent) ?? $bands->last();

        return [
            'grade' => $band->grade,
            'point' => $band->grade_point,
            'fail' => $band->is_fail,
            'remark' => $band->remark,
        ];
    }

    /** Bands for display on report cards and result sheets. */
    public function legend(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'has_points' => $this->hasPoints(),
            'bands' => $this->bands->sortByDesc('min_percent')->values()->map(fn (GradeBand $b) => [
                'grade' => $b->grade,
                'min_percent' => $b->min_percent,
                'grade_point' => $b->grade_point,
                'remark' => $b->remark,
                'is_fail' => $b->is_fail,
            ])->all(),
        ];
    }
}
