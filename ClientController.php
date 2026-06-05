<?php

namespace App\Http\Controllers;

use App\Helpers\AppSupport;
use App\Models\User;
use App\Models\DocumentViewsModel;
use App\Models\DocsModel;
use App\Models\Sign;
use App\Models\ShareDocs;
use App\Models\UserVerificationDoc;
use App\Models\Survey;
use App\Models\ClientExtraDetail;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;

class ClientController extends Controller
{
    public function view(Request $request)
    {
        $company = AppSupport::getCompanyOfAuthUser();
        if (!$request->has('phone')) {
            return redirect('dashboard')->with('error', 'Invalid Request');
        }

        $phone = $request->phone;

        $client = User::where('phone', $phone)->first();
        if (!$client) {
            return redirect('dashboard')->with('error', 'Client Not Found');
        }

        // 1. Fetch document views (accepted/survey) with limited fields and eager loaded relation
        $documentViewsDocs = DocumentViewsModel::where('user_id', $client->id)
            ->where('sender_id', $company->id)
            ->whereIn('status', ['accepted', 'survey'])
            ->with(['docsData:id,text,archived_at'])
            ->select(['id', 'user_id', 'sender_id', 'document_id', 'status', 'created_at', 'doc_hash'])
            ->get();

        // 2. Fetch sent documents with limited fields
        $sentDocuments = DocsModel::where('user_id', $client->id)
            ->where('sent_by', $company->id)
            ->select(['id', 'text', 'doc_token', 'created_at'])
            ->get();

        // 3. Fetch signed documents with limited fields
        $signedDocuments = Sign::where('user_id', $client->id)
            ->where('sender_id', $company->id)
            ->select(['id', 'name', 'hash', 'created_at'])
            ->get();

        // 4. Fetch shared documents with limited fields and eager loaded relation
        $sharedDocuments = ShareDocs::where('user_id', $client->id)
            ->where('business_id', $company->id)
            ->with(['docsData:id,text'])
            ->select(['id', 'user_id', 'business_id', 'document_id', 'created_at'])
            ->get();

        // 5. Fetch verification documents grouped by completion_id
        $verificationDocs = UserVerificationDoc::where('user_id', $client->id)
            ->whereNotNull('completion_id')
            ->select(['id', 'id_path', 'selfie_path', 'verification_date', 'created_at', 'completion_id', 'user_id', 'is_verified'])
            ->get()
            ->groupBy('completion_id');

        // Map DocumentViewsDocs
        $documentsA = [];
        foreach ($documentViewsDocs as $doc) {
            $type = ($doc->status == "survey") ? "Survey" : "Requested";
            $docsTableId = $doc->docsData->id ?? null;
            if ($docsTableId === null) continue;
            $documentsA[] = (object) [
                'name' => $doc->docsData->text ?? null,
                'type' => $type,
                'path' => "document/" . $doc->doc_hash,
                'created_at' => $doc->created_at,
                'docs_table_id' => $docsTableId,
                'archived_at' => $doc->docsData->archived_at ?? null,
            ];
        }

        // Map SentDocuments
        $documentsB = [];
        foreach ($sentDocuments as $doc) {
            $documentsB[] = (object) [
                'docs_table_id' => $doc->id,
                'name' => $doc->text,
                'type' => "Sent",
                'path' => "sent_document/" . $doc->doc_token,
                'created_at' => $doc->created_at,
            ];
        }

        // Map SignedDocuments
        $documentsC = [];
        foreach ($signedDocuments as $doc) {
            $documentsC[] = (object) [
                'name' => $doc->name,
                'type' => "Signed",
                'path' => "sign/" . $doc->hash,
                'created_at' => $doc->created_at,
                'docs_table_id' => $doc->hash,
            ];
        }

        // Map SharedDocuments
        $documentsD = [];
        foreach ($sharedDocuments as $doc) {
            $docsTableId = $doc->docsData->id ?? null;
            if ($docsTableId === null) continue;
            $documentsD[] = (object) [
                'name' => $doc->docsData->text ?? null,
                'type' => "Shared",
                'path' => "share_document/" . $doc->id,
                'created_at' => $doc->created_at,
                'docs_table_id' => $docsTableId,
            ];
        }

        // Map VerificationDocs
        $documentsE = [];
        foreach ($verificationDocs as $group) {
            $idDocument = $group->first(fn($d) => $d->id_path !== null);
            $selfieDocument = $group->first(fn($d) => $d->selfie_path !== null);

            $idPath = $idDocument->id_path ?? null;
            $selfiePath = $selfieDocument->selfie_path ?? null;

            if ($idPath && $selfiePath) {
                $extension = pathinfo($idPath, PATHINFO_EXTENSION);
                $idHash = $extension == 'verime' ? pathinfo(pathinfo($idPath, PATHINFO_FILENAME), PATHINFO_FILENAME) : pathinfo($idPath, PATHINFO_FILENAME);

                $extension = pathinfo($selfiePath, PATHINFO_EXTENSION);
                $imageHash = $extension == 'verime' ? pathinfo(pathinfo($selfiePath, PATHINFO_FILENAME), PATHINFO_FILENAME) : pathinfo($selfiePath, PATHINFO_FILENAME);
            } else {
                continue;
            }

            $record = $group->first();
            $documentsE[] = (object) [
                'name' => 'Verification Doc_' . $record->verification_date,
                'type' => 'Verification',
                'path' => "verification/$idHash-$imageHash?user_id={$record->user_id}&completion_id={$record->completion_id}&id_hash={$idHash}&image_hash={$imageHash}",
                'is_verified' => (bool) $record->is_verified,
                'created_at' => $record->created_at,
                'docs_table_id' => "users/{$record->user_id}/completion_id/{$record->completion_id}/id_hash/{$idHash}/image_hash/{$imageHash}",
                '_verification_info' => [
                    'idDocument' => $idDocument,
                    'selfieDocument' => $selfieDocument,
                    'idHash' => $idHash,
                    'imageHash' => $imageHash,
                    'is_verified' => $selfieDocument->is_verified,
                ]
            ];
        }

        // Merge arrays efficiently
        $merged = array_merge($documentsA, $documentsB, $documentsC, $documentsD, $documentsE);

        // Unique by docs_table_id using fast key lookup
        $uniqueMerged = [];
        foreach ($merged as $doc) {
            $key = $doc->docs_table_id;
            if (!isset($uniqueMerged[$key])) {
                $uniqueMerged[$key] = $doc;
            }
        }
        $uniqueMergedList = array_values($uniqueMerged);

        $mergedDocuments = collect($uniqueMergedList);

        $page = (!empty(@$_GET['page'])) ? $_GET['page'] : 1;
        $paginatedDocuments = $this->paginate_array($mergedDocuments, 8, $page, ['path' => request()->url() . '?phone=' . $phone]);

        // Defer file existence check and PDF generation ONLY for the paginated page items
        foreach ($paginatedDocuments as $doc) {
            if ($doc->type === 'Verification' && isset($doc->_verification_info)) {
                $info = $doc->_verification_info;
                if (!Storage::disk('temp')->exists("{$info['idHash']}-{$info['imageHash']}.pdf")) {
                    AppSupport::createPDFWithIDandSelfie(
                        $info['idDocument'],
                        $info['selfieDocument'],
                        $info['idHash'],
                        $info['imageHash'],
                        $info['is_verified']
                    );
                }
                unset($doc->_verification_info);
            }
        }

        // Query surveys
        $query = Survey::select(
            'surveys.*',
            'questionsets.title',
            'questionsets.id as questionSetId',
            'questionsets.type as questionSetType',
            'users.first_name',
            'users.last_name'
        )
            ->join('questionsets', 'questionsets.id', '=', 'surveys.formId')
            ->join('users', 'users.id', '=', 'surveys.userId')
            ->where('questionsets.businessId', '=', $company->id)
            ->where('surveys.userId', '=', $client->id);

        // Question set filter
        if ($request->has('question_set') && !empty($request->question_set)) {
            $query->where('questionsets.title', 'LIKE', '%' . $request->question_set . '%');
        }

        // Status filter
        if ($request->has('application_status') && !empty($request->application_status)) {
            $query->where('surveys.application_status', $request->application_status);
        }

        $surveys = $query->orderBy('surveys.created_at', 'desc')->paginate();

        $extraDetails = ClientExtraDetail::where('user_id', $client->id)
            ->select('additional_fields')
            ->first();

        $extraDetailsFields = $extraDetails ? json_decode($extraDetails->additional_fields, true) : [];

        return view('client.info', [
            'phone' => $client->phone,
            'clientName' => $client->first_name . ' ' . $client->last_name,
            'documentViewsDocs' => $paginatedDocuments,
            'surveys' => $surveys,
            'extraDetailsFields' => $extraDetailsFields,
        ]);
    }

    public function paginate_array($items, $perPage = 8, $page = null, $options = [])
    {
        $page = $page ?: (Paginator::resolveCurrentPage() ?: 1);
        $items = $items instanceof Collection ? $items : Collection::make($items);
        return new LengthAwarePaginator($items->forPage($page, $perPage), $items->count(), $perPage, $page, $options);
    }
}
