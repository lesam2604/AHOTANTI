<?php

namespace App\Http\Controllers\Api\v1;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Operation;
use App\Models\OperationCancelRequest;
use App\Models\CollaboratorBalance;
use Illuminate\Support\Facades\DB;

class OperationCancellationRequestController extends Controller
{
    /**
     * Un collaborateur envoie une demande d’annulation.
     * POST /api/v1/operations-cancel/request/{operationId}
     */
    public function requestCancellation(Request $request, $operationId)
    {
        $user = $request->user();                  // Utilisateur connecté (Sanctum)
        $operation = Operation::findOrFail($operationId);

        // Autoriser uniquement si l’opération est dans la même société que le collaborateur
        if ($operation->company_id !== $user->company_id) {
            return response()->json(['message' => "Opération non autorisée pour cet utilisateur."], 403);
        }

        // Seules les opérations approuvées peuvent être annulées
        if ($operation->status !== 'approved') {
            return response()->json(['message' => "Cette opération n'est pas éligible à l'annulation."], 422);
        }

        // Vérifier qu’il n’existe pas déjà une demande en attente pour cette opération
        $existing = OperationCancelRequest::where('operation_id', $operation->id)
            ->where('status', 'pending')
            ->exists();
        if ($existing) {
            return response()->json(['message' => "Une demande d'annulation est déjà en attente."], 422);
        }

        // Créer la demande d’annulation (requested_by = user_id du collaborateur)
        OperationCancelRequest::create([
            'operation_id' => $operation->id,
            'requested_by' => $user->id,
            'status'       => 'pending',
        ]);

        return response()->json(['message' => 'Demande d’annulation envoyée avec succès.']);
    }

    /**
     * (Optionnel) Valider une demande via l'API.
     */
    public function approveCancellation(Request $request, $requestId)
    {
        $req = OperationCancelRequest::findOrFail($requestId);

        if ($req->status !== 'pending') {
            return response()->json(['message' => 'Demande déjà traitée.'], 422);
        }

        DB::transaction(function () use ($req) {
            $operation = $req->operation;
            $amount    = $operation->amount;

            // Créditer le collaborateur
            $collabBal = CollaboratorBalance::firstOrCreate(
                ['user_id' => $req->requested_by],
                ['balance' => 0, 'currency' => 'FCFA', 'updated_by' => auth()->id()]
            );
            $collabBal->balance += $amount;
            $collabBal->updated_by = auth()->id();
            $collabBal->save();

            // Débiter le partenaire (via user du partenaire)
            $partnerUserId = $operation->partner->user_id ?? null;
            if ($partnerUserId) {
                $partnerBal = CollaboratorBalance::firstOrCreate(
                    ['user_id' => $partnerUserId],
                    ['balance' => 0, 'currency' => 'FCFA', 'updated_by' => auth()->id()]
                );
                $partnerBal->balance -= $amount;
                $partnerBal->updated_by = auth()->id();
                $partnerBal->save();
            }

            // Remettre l’opération en attente
            $operation->status = 'pending';
            $operation->save();

            // Mettre à jour la demande
            $req->status   = 'approved';
            $req->admin_id = auth()->id();
            $req->save();
        });

        return response()->json(['message' => 'Demande d’annulation approuvée.']);
    }

    /**
     * (Optionnel) Rejeter une demande via l'API.
     */
    public function rejectCancellation(Request $request, $requestId)
    {
        $req = OperationCancelRequest::findOrFail($requestId);

        if ($req->status !== 'pending') {
            return response()->json(['message' => 'Demande déjà traitée.'], 422);
        }

        $req->status   = 'rejected';
        $req->admin_id = auth()->id();
        $req->save();

        return response()->json(['message' => 'Demande d’annulation rejetée.']);
    }

    /**
     * Liste des demandes (JSON).
     */
    public function listRequests()
    {
        $requests = OperationCancelRequest::with(['user','operation'])
            ->orderBy('created_at','desc')
            ->get();

        return response()->json($requests);
    }
}
