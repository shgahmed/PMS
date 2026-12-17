<?php

namespace Modules\Construction\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Support\Auditable;

/** A permit or clearance the project needs. */
class Approval extends Model
{
    use Auditable;

    public const STATUSES = ['not_started', 'applied', 'in_review', 'approved', 'rejected'];

    /** The usual list for a building in Bangladesh: [kind, English, Bangla, authority, stage, mandatory]. */
    public const TEMPLATE = [
        ['land_use', 'Land use / land clearance', 'ভূমি ব্যবহার / ভূমি ছাড়পত্র', 'Land office', 'pre', true],
        ['soil_test', 'Soil test report', 'মাটি পরীক্ষার রিপোর্ট', 'Soil testing lab', 'pre', true],
        ['building_plan', 'Building plan approval', 'ইমারত নকশা অনুমোদন', 'RAJUK / CDA / KDA', 'pre', true],
        ['environment', 'Environmental clearance', 'পরিবেশ ছাড়পত্র', 'Department of Environment', 'pre', false],
        ['fire_plan', 'Fire safety plan clearance', 'অগ্নি নিরাপত্তা নকশা ছাড়পত্র', 'Fire Service & Civil Defence', 'pre', false],
        ['electricity', 'Electricity connection', 'বিদ্যুৎ সংযোগ', 'DESCO / DPDC / REB', 'post', false],
        ['gas', 'Gas connection', 'গ্যাস সংযোগ', 'Titas / local gas company', 'post', false],
        ['water_sewer', 'Water and sewer connection', 'পানি ও পয়ঃসংযোগ', 'WASA', 'post', false],
        ['lift_licence', 'Lift licence', 'লিফট লাইসেন্স', 'Chief Inspector of Lifts', 'post', false],
        ['completion', 'Completion / occupancy certificate', 'নির্মাণ সমাপ্তি / বসবাসের সনদ', 'RAJUK / CDA / KDA', 'post', true],
    ];

    protected $table = 'cons_approvals';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['mandatory' => 'boolean', 'applied_on' => 'date', 'approved_on' => 'date', 'expires_on' => 'date', 'fee' => 'decimal:2'];
    }

    public function label(): string
    {
        return (app()->getLocale() === 'bn' && $this->title_bn) ? $this->title_bn : $this->title;
    }

    public function auditBuildingId(): ?int
    {
        return Project::query()->whereKey($this->project_id)->value('building_id');
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}