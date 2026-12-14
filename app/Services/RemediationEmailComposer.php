<?php

namespace App\Services;

use App\Enums\EmailKind;
use App\Exceptions\MissingEmailData;
use App\Models\Job;
use App\Models\MessageTemplate;
use App\Support\ComposedEmail;

class RemediationEmailComposer
{
    public function templateFor(EmailKind $kind, Job $job): ?MessageTemplate
    {
        $query = MessageTemplate::where('data_id', $kind->templateDataId())->where('is_active', 1);

        if (! $kind->isNotice()) {
            return $query->where('type', 'email')->first();
        }

        $type = match ($job->job_remediation_type) {
            'Cat1' => 'cat1',
            'NC' => 'nc',
            default => null,
        };

        return $type === null ? null : $query->where('remediation_type', $type)->first();
    }

    public function compose(EmailKind $kind, Job $job): ComposedEmail
    {
        $job->loadMissing(['installer.user', 'client.user', 'jobMeasure', 'property']);

        $installer = $job->installer?->user;
        $client = $job->client?->user;
        $template = $this->templateFor($kind, $job);

        $missing = array_keys(array_filter([
            'template' => $template === null,
            'installer email' => blank($installer?->email),
            'client' => $client === null,
            'measure' => $job->jobMeasure === null,
            'property' => $job->property === null,
        ]));

        if ($missing !== []) {
            throw new MissingEmailData('Missing: '.implode(', ', $missing));
        }

        $appUrl = (string) config('app.url');

        $subject = match ($kind) {
            EmailKind::ResultFailed => $job->job_remediation_type.' - '.$template->subject,
            EmailKind::ResultPassed => 'Passed - '.$template->subject,
            default => (string) $template->subject,
        };

        return new ComposedEmail($installer->email, $subject, $template->content, array_map('strval', [
            '_INSTALLER_NAME_' => $installer->firstname.' '.$installer->lastname,
            '_CERT_NO_' => $job->cert_no,
            '_CLIENT_' => $client->firstname.' '.$client->lastname,
            '_UMR_' => $job->jobMeasure->umr,
            '_INSPECTION_DATE_' => $job->schedule_date,
            '_NC_TYPE_' => $job->job_remediation_type,
            '_REMEDIATION_DEADLINE_' => $job->rework_deadline,
            '_HOUSENAME_NUMBER_' => $job->property->house_flat_prefix,
            '_ADDRESS_LINE_1_' => $job->property->address1,
            '_POSTCODE_' => $job->property->postcode,
            '_LINK_' => $kind->isNotice() ? $appUrl : '<a href="'.$appUrl.'">'.$appUrl.'</a>',
        ]));
    }
}
