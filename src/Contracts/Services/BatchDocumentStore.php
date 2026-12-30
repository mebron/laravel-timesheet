<?php

declare(strict_types=1);

namespace Mebron\Timesheet\Contracts\Services;

use Mebron\Timesheet\Data\Services\ClientDocumentData;
use Mebron\Timesheet\Models\Client;

/** Optional: a store that reads many clients at once keeps the service dashboard and expiry report fast. */
interface BatchDocumentStore extends DocumentStore
{
    /**
     * @param  list<Client>  $clients
     * @return array<int, list<ClientDocumentData>> Client id => documents. Clients without documents may be left out.
     */
    public function forClients(array $clients): array;
}
