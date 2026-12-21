<?php

namespace App\Http\Controllers;

use App\Models\ContractVersion;
use Illuminate\Http\Request;

/**
 * DEC-024 — Administration des versions de CGU / contrat.
 *
 * Principes :
 * - une seule version active par public (livreur, client, commercant) ;
 * - une version deja publiee n'est jamais modifiee : on en cree une nouvelle
 *   et on l'active, l'ancienne restant consultable avec sa date ;
 * - l'empreinte (content_hash) porte sur le PDF quand il y en a un, sinon sur
 *   le texte. C'est elle qui prouve ce qui a ete accepte.
 */
class ContractVersionController extends Controller
{
    public const AUDIENCES = ['delivery_man', 'client', 'merchant'];

    public function index()
    {
        $pageTitle = __('message.contract_versions');

        $versions = ContractVersion::withCount('acceptances')
            ->orderBy('audience')
            ->orderByDesc('is_active')
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->get()
            ->groupBy('audience');

        return view('contract-version.index', [
            'pageTitle' => $pageTitle,
            'versions'  => $versions,
            'audiences' => self::AUDIENCES,
        ]);
    }

    public function store(Request $request)
    {
        $request->validate([
            'audience'          => 'required|in:' . implode(',', self::AUDIENCES),
            'version'           => 'required|string|max:50',
            'title'             => 'nullable|string|max:255',
            'content'           => 'nullable|string',
            'contract_document' => 'nullable|file|mimes:pdf|max:10240',
            'activate'          => 'nullable',
        ]);

        if (!$request->hasFile('contract_document') && blank($request->input('content'))) {
            return back()
                ->withInput()
                ->withErrors(['content' => __('message.contract_need_text_or_pdf')]);
        }

        $exists = ContractVersion::where('audience', $request->audience)
            ->where('version', $request->version)
            ->exists();

        if ($exists) {
            return back()
                ->withInput()
                ->withErrors(['version' => __('message.contract_version_exists')]);
        }

        $model = new ContractVersion();
        $model->audience = $request->audience;
        $model->version = $request->version;
        $model->title = $request->title;
        $model->content = $request->input('content');
        $model->is_active = false;
        $model->save();

        if ($request->hasFile('contract_document')) {
            $file = $request->file('contract_document');
            // L'empreinte porte sur le fichier reellement televerse.
            $model->content_hash = hash_file('sha256', $file->getRealPath());
            $model->document_path = $file->getClientOriginalName();
            $model->save();

            // Nom de fichier sans accent ni espace : un nom accentue produit
            // une URL que le serveur ne sert pas toujours (404 constate le
            // 2026-12-07). Le nom d'origine reste dans `document_path`.
            $model->clearMediaCollection('contract_document');
            $model->addMedia($file)
                ->usingFileName($this->safeFileName($model))
                ->toMediaCollection('contract_document');
        }

        if ($request->boolean('activate')) {
            $model->activate();
        }

        return redirect()
            ->route('contract-version.index')
            ->withSuccess(__('message.save_form', ['form' => __('message.contract_version')]));
    }

    /** Nom de fichier stable et sans caractere special : contrat-<public>-<version>.pdf */
    private function safeFileName(ContractVersion $model): string
    {
        $slug = strtolower($model->audience . '-' . $model->version);
        $slug = preg_replace('/[^a-z0-9._-]+/', '-', $slug);
        $slug = trim((string) $slug, '-');

        return 'contrat-' . ($slug === '' ? 'version' : $slug) . '.pdf';
    }

    /** Rend une version active ; les autres du meme public sont desactivees. */
    public function activate($id)
    {
        $model = ContractVersion::findOrFail($id);
        $model->activate();

        return redirect()
            ->route('contract-version.index')
            ->withSuccess(__('message.contract_version_activated', ['version' => $model->version]));
    }

    /**
     * Archive une version : elle cesse d'etre active mais reste consultable.
     * Une version deja acceptee n'est jamais supprimee.
     */
    public function archive($id)
    {
        $model = ContractVersion::findOrFail($id);
        $model->is_active = false;
        $model->save();

        return redirect()
            ->route('contract-version.index')
            ->withSuccess(__('message.contract_version_archived', ['version' => $model->version]));
    }
}
