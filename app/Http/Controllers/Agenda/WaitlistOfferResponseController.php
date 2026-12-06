<?php

namespace App\Http\Controllers\Agenda;

use App\Actions\Agenda\WaitlistOffers;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Botones "Sí, la tomo" / "No la tomo" de la notificación push: el service worker contesta por POST con el token de la
 * oferta (que identifica al alumno; sin sesión ni CSRF) y muestra el mensaje que regresa.
 */
class WaitlistOfferResponseController extends Controller
{
    public function __invoke(Request $request, string $token, WaitlistOffers $offers): JsonResponse
    {
        $answer = $request->validate(['answer' => ['required', 'in:accept,decline']])['answer'];
        $booking = $offers->findByToken($token);

        if ($booking === null || ! $booking->offerIsOpen()) {
            return response()->json(['message' => __('agenda.offer.not_found')], 404);
        }

        $user = $booking->student?->user_id ? User::find($booking->student->user_id) : null;

        try {
            if ($answer === 'accept') {
                $offers->accept($booking, $user);

                return response()->json(['message' => __('agenda.offer.accepted')]);
            }

            $offers->decline($booking, $user);

            return response()->json(['message' => __('agenda.offer.declined')]);
        } catch (ValidationException) {
            return response()->json(['message' => __('agenda.offer.expired')], 422);
        }
    }
}
