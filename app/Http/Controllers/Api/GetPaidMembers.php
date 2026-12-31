<?php

namespace App\Http\Controllers\Api;

use App\Enums\AssociationStatus;
use App\Http\Controllers\Controller;
use App\Models\EinundzwanzigPleb;
use App\Services\MembershipService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;

/**
 * GET /api/members/{year} — Mitgliederliste fuer externe Dienste wie NIP-05.
 * /api/members/current folgt dem Beitragsjahr automatisch.
 * Im ersten Quartal 2027 zaehlt fuer 2027 auch der bezahlte Beitrag von 2026.
 *
 * BEWUSST UNAUTHENTIFIZIERT (entschieden 2026-08-06). Das ist kein Versehen und kein
 * offener Befund: Der Endpunkt hat externe Konsumenten, jede Aenderung an Zugang,
 * Feldliste oder Route waere ein Breaking Change. Er bleibt deshalb unversioniert und
 * offen; die neue `/api/v1`-Flaeche fuehrt dieses Muster NICHT fort.
 *
 * Offengelegt wird damit nicht der npub — der ist auf Nostr ohnehin oeffentlich —,
 * sondern die VERKNUEPFUNG "dieser Pubkey ist Mitglied bei EINUNDZWANZIG und hat
 * fuer Jahr X oder innerhalb der Nachfrist fuer das Vorjahr bezahlt". Wer den Endpunkt aufruft, kann fuer jeden beliebigen Pubkey
 * genau das nachschlagen. Die Frage nach Rechtsgrundlage bzw. Opt-in pro Mitglied ist
 * ausdruecklich noch offen (Plan `docs/plans/2026-08-06T1114-mitgliedschafts-api.md`,
 * Offene Frage 1) — die Entscheidung, den Endpunkt offen zu lassen, ist davon unberuehrt.
 * Zu pruefen ist sie nach revDSG: EINUNDZWANZIG ist ein Schweizer Verein nach
 * Art. 60 ff. ZGB mit Sitz in Zug, KEIN eingetragener Verein deutschen Rechts.
 *
 * DIE `select()`-ZEILE IST DER EINZIGE SCHUTZ DER PERSONENDATEN und darf nicht
 * erweitert werden. `EinundzwanzigPleb` hat kein `$hidden`; CipherSweet verschluesselt
 * `email` nur at rest und entschluesselt bei der Serialisierung. Ein zusaetzliches Feld
 * in der Liste — oder ein `select()`, das entfaellt — veroeffentlicht die Klartext-
 * E-Mail-Adressen aller zahlenden Mitglieder in derselben oeffentlichen Antwort.
 * Dasselbe gilt fuer `application_text` und `archived_application_text`.
 *
 * Der Regressionsschutz dazu steht in `tests/Feature/GetPaidMembersTest.php` (Allowlist
 * nach dem Muster `toHaveKeys()->not->toHaveKeys()`).
 *
 * DIE AUSGEGEBENE `id` UEBERLEBT EINE LOESCHUNG — sie ist der Primaerschluessel, und
 * die Anonymisierung behaelt die Zeile ja gerade. Deshalb schliesst die Abfrage unten
 * geloeschte Saetze aus: ohne das re-identifizierte ein Vorher/Nachher-Vergleich
 * dieser oeffentlichen Antwort jede Loeschung ueber die unveraenderte `id`.
 */
class GetPaidMembers extends Controller
{
    public function __invoke(string $year): JsonResponse
    {
        if ($year === 'current') {
            $year = (string) app(MembershipService::class)->currentYear();
        }

        $paidMembers = EinundzwanzigPleb::query()
            ->where(function (Builder $members) use ($year): void {
                $members->whereHas('paymentEvents', fn (Builder $payments) => $payments
                    ->where('year', $year)->where('paid', true));

                if ($year === '2027' && MembershipService::inRenewalGracePeriod()) {
                    $members->orWhere(fn (Builder $renewals) => $renewals
                        ->where('association_status', '!=', AssociationStatus::DEFAULT)
                        ->whereHas('paymentEvents', fn (Builder $payments) => $payments
                            ->where('year', 2026)->where('paid', true)));
                }
            })
            /*
             * GELOESCHTE MITGLIEDER FALLEN HIER HERAUS (2026-08-07).
             *
             * Ihr Beitragssatz bleibt erhalten — das ist der Zweck der
             * Anonymisierung —, also passten sie weiter auf "hat fuer Jahr X
             * bezahlt" und standen mit ihrem Tombstone in dieser oeffentlichen
             * Liste. Zusammen mit der `id`, die diese Antwort ausgibt und die
             * eine Loeschung ueberlebt, machte das jede Loeschung rueckwirkend
             * aufloesbar: zwei Abrufe zu verschiedenen Zeitpunkten, und
             * `{"id":1,"npub":"npub1zemw3w8q…"}` steht neben
             * `{"id":1,"npub":"deleted-5a224d7f98a1…"}`. Ein unauthentifizierter
             * GET genuegte.
             *
             * Feldliste, Route und Zugang bleiben unveraendert — es faellt
             * nichts weg ausser Datensaetzen, deren Person der Verein auf ihr
             * Verlangen hin nicht mehr fuehren darf.
             */
            ->notErased()
            ->select('id', 'npub', 'pubkey', 'nip05_handle')
            ->get();

        return response()->json($paidMembers);
    }
}
