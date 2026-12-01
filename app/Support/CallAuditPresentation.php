<?php

namespace App\Support;

final class CallAuditPresentation
{
    public static function complianceBarClass(?float $percentage): string
    {
        if ($percentage === null) {
            return 'bg-slate-300';
        }

        return $percentage >= 85 ? 'bg-emerald-500' : ($percentage >= 70 ? 'bg-amber-400' : 'bg-rose-500');
    }

    public static function complianceCellClass(?float $percentage): string
    {
        if ($percentage === null) {
            return 'bg-slate-100 text-gray-500';
        }

        return $percentage >= 85
            ? 'bg-emerald-100 text-emerald-800'
            : ($percentage >= 70 ? 'bg-amber-100 text-amber-800' : 'bg-rose-100 text-rose-800');
    }
}
