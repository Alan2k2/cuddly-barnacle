<?php

namespace App\Services;

use App\Models\Document;
use Illuminate\Container\Attributes\Tag;
use Illuminate\Support\Facades\DB;

final class DocumentLifecycle
{
    /** @param iterable<DocumentPosting> $postings */
    public function __construct(
        private readonly DocumentCatalog $catalog,
        private readonly DocumentInput $input,
        #[Tag('erp.posting')] private readonly iterable $postings,
    ) {}

    public function create(string $type, array $input): Document
    {
        $definition = $this->catalog->definition($type);
        $data = $this->input->validate($input, $definition);

        return DB::transaction(fn () => $this->createDraft($type, $definition, $data), 3);
    }

    public function update(int $id, array $input): Document
    {
        return DB::transaction(function () use ($id, $input) {
            $document = $this->lock($id, 0);
            $definition = $this->catalog->definition($document->type);
            $document->update($this->input->validate($input, $definition));

            return $document;
        }, 3);
    }

    public function submit(int $id): Document
    {
        return DB::transaction(function () use ($id) {
            $document = $this->lock($id, 0);
            $definition = $this->catalog->definition($document->type);
            $document->fill($this->input->validate($document->only('title', 'custom_data'), $definition));

            foreach ($this->postings as $posting) {
                $posting->submit($document, $definition);
            }

            $document->update(['docstatus' => 1]);

            return $document;
        }, 3);
    }

    public function cancel(int $id): Document
    {
        return DB::transaction(function () use ($id) {
            $document = $this->lock($id, 1);

            foreach ($this->postings as $posting) {
                $posting->cancel($document);
            }

            $document->update(['docstatus' => 2]);

            return $document;
        }, 3);
    }

    public function amend(int $id): Document
    {
        return DB::transaction(function () use ($id) {
            $document = $this->lock($id, 2);
            abort_if(Document::where('amends_id', $id)->exists(), 409, 'This document already has an amendment.');

            return $this->createDraft($document->type, $this->catalog->definition($document->type), [
                'title' => $document->title,
                'custom_data' => $document->custom_data,
                'amends_id' => $id,
            ]);
        }, 3);
    }

    private function createDraft(string $type, array $definition, array $data): Document
    {
        $series = $definition['prefix'].'-'.now()->year;
        DB::table('naming_series')->insertOrIgnore(['series' => $series]);
        $sequence = DB::table('naming_series')->where('series', $series);
        $next = $sequence->lockForUpdate()->first()->last_number + 1;
        $sequence->update(['last_number' => $next]);

        return Document::create($data + [
            'type' => $type,
            'number' => sprintf('%s-%05d', $series, $next),
            'docstatus' => 0,
        ]);
    }

    private function lock(int $id, int $status): Document
    {
        $document = Document::lockForUpdate()->findOrFail($id);
        abort_unless($document->docstatus === $status, 409, 'This action is unavailable in the current document status.');

        return $document;
    }
}
