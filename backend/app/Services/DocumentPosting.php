<?php

namespace App\Services;

use App\Models\Document;

/** Posting actions execute inside the document lifecycle transaction. */
interface DocumentPosting
{
    public function submit(Document $document, array $definition): void;

    public function cancel(Document $document): void;
}
