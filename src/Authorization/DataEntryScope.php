<?php

declare(strict_types=1);

namespace OpenAccounts\Authorization;

final class DataEntryScope
{
    public const JOURNAL = "j.status = 'posted' AND j.kind = 'normal' AND EXISTS (
        SELECT 1 FROM audit_events scope_event
        WHERE scope_event.actor_id = j.created_by AND scope_event.action = 'journal.normal'
          AND CAST(JSON_UNQUOTE(JSON_EXTRACT(scope_event.details, '$.journal')) AS UNSIGNED) = j.id
          AND JSON_UNQUOTE(JSON_EXTRACT(scope_event.details, '$.money_workflow')) IN ('in', 'out')
    )";
}
