<?php

namespace App\Services;

use App\Models\Company;
use App\Models\Person;

class HikCentralCompanyAssignment
{
    public function observe(Person $person, ?string $orgCode): void
    {
        $person->hikcentral_org_code = $orgCode !== '' ? $orgCode : null;
        $this->apply($person, $this->companyId($person->hikcentral_org_code));
    }

    public function reconcile(?string $orgCode): void
    {
        if ($orgCode === null || $orgCode === '') {
            return;
        }

        $companyId = $this->companyId($orgCode);
        Person::where('hikcentral_org_code', $orgCode)->orderBy('id')->each(function (Person $person) use ($companyId): void {
            $this->apply($person, $companyId);
        });
    }

    private function companyId(?string $orgCode): ?int
    {
        $id = $orgCode === null ? null : Company::whereHas('hikcentralGroups', fn ($query) => $query
            ->where('hikcentral_index_code', $orgCode))->value('id');

        return $id === null ? null : (int) $id;
    }

    private function apply(Person $person, ?int $companyId): void
    {
        if ($companyId !== null) {
            $person->company_id = $companyId;
            $person->company_from_hikcentral = true;
        } elseif ($person->company_from_hikcentral) {
            $person->company_id = null;
            $person->company_from_hikcentral = false;
        }
        if ($person->isDirty()) {
            $person->save();
        }
    }
}
