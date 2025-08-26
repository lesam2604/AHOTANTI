<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\OperationCancelRequest;
use App\Models\CollaboratorBalance;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class OperationCancelController extends Controller
{
    public function index()
    {
        $requests = OperationCancelRequest::with(['user','operation'])
            ->orderBy('created_at','desc')
            ->get();

        return view('admin.operations-cancel.index', compact('requests'));
    }

    public function list()
    {
        $requests = OperationCancelRequest::with(['user','operation'])
            ->orderBy('created_at','desc')
            ->get();

        return response()->json(['ok'=>true,'requests'=>$requests]);
    }

    public function approve($id)
    {
        $req = OperationCancelRequest::findOrFail($id);

        if ($req->status !== 'pending') {
            return response()->json(['ok'=>false,'message'=>'Demande déjà traitée.']);
        }

        DB::transaction(function () use ($req) {
            $operation = $req->operation;
            $amount    = $operation->amount;

            // Créditer le collaborateur (requested_by)
            $collabBal = CollaboratorBalance::firstOrCreate(
                ['user_id' => $req->requested_by],
                ['balance' => 0, 'currency' => 'FCFA', 'updated_by' => Auth::id()]
            );
            $collabBal->balance += $amount;
            $collabBal->updated_by = Auth::id();
            $collabBal->save();

            // Débiter le partenaire (user_id du partenaire)
            $partnerUserId = $operation->partner->user_id ?? null;
            if ($partnerUserId) {
                $partnerBal = CollaboratorBalance::firstOrCreate(
                    ['user_id' => $partnerUserId],
                    ['balance' => 0, 'currency' => 'FCFA', 'updated_by' => Auth::id()]
                );
                $partnerBal->balance -= $amount;
                $partnerBal->updated_by = Auth::id();
                $partnerBal->save();
            }

            // Remettre l’opération en attente
            $operation->status = 'pending';
            $operation->save();

            // Mettre à jour la demande
            $req->status   = 'approved';
            $req->admin_id = Auth::id();
            $req->save();
        });

        return response()->json(['ok'=>true,'message'=>'Demande approuvée.']);
    }

    public function reject($id)
    {
        $req = OperationCancelRequest::findOrFail($id);

        if ($req->status !== 'pending') {
            return response()->json(['ok'=>false,'message'=>'Demande déjà traitée.']);
        }

        $req->status   = 'rejected';
        $req->admin_id = Auth::id();
        $req->save();

        return response()->json(['ok'=>true,'message'=>'Demande rejetée.']);
    }
}
