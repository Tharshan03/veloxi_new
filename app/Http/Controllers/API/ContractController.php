<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\ContractAcceptance;
use App\Models\ContractVersion;
use App\Notifications\ContractOtpNotification;
use Illuminate\Http\Request;

/**
 * DEC-024 (2026-12-06) — Acceptation du contrat confirmee par OTP.
 *
 * Niveau retenu : signature electronique SIMPLE au sens eIDAS, appuyee sur un
 * dossier de preuve (identite du compte, horodatage serveur, version et
 * empreinte du texte accepte, OTP verifie). Valeur juridique A VALIDER
 * (LEG-012) : ce code ne prejuge d'aucune validation.
 *
 * Regles :
 * - tous les horodatages viennent du serveur, jamais du telephone ;
 * - le code OTP n'est jamais renvoye par l'API ;
 * - une nouvelle version du contrat exige une nouvelle acceptation ;
 * - les acceptations passees ne sont jamais modifiees ni supprimees.
 */
class ContractController extends Controller
{
    /** Duree de validite du code, en minutes. */
    private const OTP_VALIDITY_MINUTES = 10;

    private function audienceFor($user): string
    {
        return $user->user_type === 'delivery_man' ? 'delivery_man' : 'client';
    }

    /** Version en vigueur et etat d'acceptation pour l'utilisateur connecte. */
    public function current(Request $request)
    {
        $user = auth()->user();
        $version = ContractVersion::activeFor($this->audienceFor($user));

        // Dernier contrat accepte par cet utilisateur, quelle que soit la
        // version en vigueur : c'est son exemplaire signe, qui doit rester
        // consultable meme apres la publication d'une nouvelle version.
        $signed = null;
        $lastAcceptance = ContractAcceptance::where('user_id', $user->id)
            ->whereNotNull('accepted_at')
            ->orderByDesc('accepted_at')
            ->first();

        if ($lastAcceptance !== null) {
            $signedVersion = ContractVersion::find($lastAcceptance->contract_version_id);
            $signed = [
                'version'      => $lastAcceptance->contract_version,
                'accepted_at'  => $lastAcceptance->accepted_at,
                'content_hash' => $lastAcceptance->contract_hash,
                'title'        => $signedVersion?->title,
                'document_url' => $signedVersion?->document_url,
            ];
        }

        if ($version === null) {
            return json_custom_response([
                'has_contract'    => false,
                'signed_contract' => $signed,
                'message'         => __('message.contract_no_active_version'),
            ]);
        }

        $acceptance = ContractAcceptance::where('user_id', $user->id)
            ->where('contract_version_id', $version->id)
            ->whereNotNull('accepted_at')
            ->first();

        return json_custom_response([
            'has_contract'    => true,
            'is_accepted'     => $acceptance !== null,
            'accepted_at'     => optional($acceptance)->accepted_at,
            'signed_contract' => $signed,
            'data'          => [
                'id'            => $version->id,
                'version'       => $version->version,
                'title'         => $version->title,
                'content'       => $version->content,
                'document_path' => $version->document_path,
                // URL publique du PDF, quand le contrat est fourni en fichier.
                'document_url'  => $version->document_url,
                'content_hash'  => $version->content_hash,
                'published_at'  => $version->published_at,
            ],
        ]);
    }

    /** Genere et envoie le code de confirmation par e-mail. */
    public function requestOtp(Request $request)
    {
        $user = auth()->user();
        $version = ContractVersion::activeFor($this->audienceFor($user));

        if ($version === null) {
            return json_message_response(__('message.contract_no_active_version'), 404);
        }

        $alreadyAccepted = ContractAcceptance::where('user_id', $user->id)
            ->where('contract_version_id', $version->id)
            ->whereNotNull('accepted_at')
            ->exists();

        if ($alreadyAccepted) {
            return json_message_response(__('message.contract_already_accepted'), 400);
        }

        $code = str_pad((string) random_int(0, 99999), 5, '0', STR_PAD_LEFT);

        // Une seule demande en cours par utilisateur et par version : la
        // nouvelle demande remplace la precedente.
        ContractAcceptance::updateOrCreate(
            [
                'user_id'             => $user->id,
                'contract_version_id' => $version->id,
            ],
            [
                'contract_version' => $version->version,
                'contract_hash'    => $version->content_hash,
                'otp_code'         => $code,
                'otp_sent_at'      => now(),
                'otp_verified_at'  => null,
                'accepted_at'      => null,
                'channel'          => 'email',
                'app_version'      => $request->input('app_version'),
            ]
        );

        $user->notify(new ContractOtpNotification(
            $code,
            $version->version,
            self::OTP_VALIDITY_MINUTES
        ));

        return json_message_response(__('message.contract_otp_sent'));
    }

    /** Verifie le code et enregistre l'acceptation. */
    public function accept(Request $request)
    {
        $request->validate(['code' => 'required|string']);

        $user = auth()->user();
        $version = ContractVersion::activeFor($this->audienceFor($user));

        if ($version === null) {
            return json_message_response(__('message.contract_no_active_version'), 404);
        }

        $acceptance = ContractAcceptance::where('user_id', $user->id)
            ->where('contract_version_id', $version->id)
            ->first();

        if ($acceptance === null || $acceptance->otp_sent_at === null) {
            return json_message_response(__('message.contract_request_otp_first'), 400);
        }

        if ($acceptance->accepted_at !== null) {
            return json_message_response(__('message.contract_already_accepted'), 400);
        }

        if ($acceptance->otp_sent_at->diffInMinutes(now()) >= self::OTP_VALIDITY_MINUTES) {
            return json_message_response(__('message.contract_otp_expired'), 400);
        }

        if (!hash_equals((string) $acceptance->otp_code, (string) $request->input('code'))) {
            return json_message_response(__('message.contract_otp_invalid'), 400);
        }

        // Horodatages poses par le serveur. Le code est efface : il a joue son
        // role, le conserver n'ajoute rien a la preuve.
        $acceptance->otp_verified_at = now();
        $acceptance->accepted_at = now();
        $acceptance->otp_code = null;
        // Copies figees, au cas ou la version evoluerait par la suite.
        $acceptance->contract_version = $version->version;
        $acceptance->contract_hash = $version->content_hash;
        $acceptance->save();

        return json_custom_response([
            'message'     => __('message.contract_accepted'),
            'accepted_at' => $acceptance->accepted_at,
            'version'     => $acceptance->contract_version,
        ]);
    }
}
