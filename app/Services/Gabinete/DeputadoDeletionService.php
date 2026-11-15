<?php

namespace App\Services\Gabinete;

use App\Models\Acao;
use App\Models\ClaimAuditoria;
use App\Models\Deputado;
use App\Models\User;
use App\Services\Asaas\AsaasService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * HARD delete do agregado Deputado (deputado + gabinete + todo o relacional).
 *
 * É um caminho PARALELO e explícito à GabineteStateMachine — que não tem (de
 * propósito) transição de "deletado". Hard, não soft: o claim/leilão depende do
 * par deputado+gabinete sumir, e `deputados.titulo_eleitoral` é UNIQUE — um soft
 * delete manteria o título ocupado e travaria o re-claim com violação de unique.
 *
 * A cascata de FKs (deputado_id em users/acoes/liderancas/user_municipios/
 * imports/exports/gabinetes/etc., e em segundo nível solicitacoes_acesso) cuida
 * das LINHAS. Este serviço trata o que a cascata NÃO cobre: tokens Sanctum,
 * assinatura no Asaas, arquivos em disco e o rastro forense.
 */
class DeputadoDeletionService
{
    public function __construct(private readonly AsaasService $asaas) {}

    public function excluir(Deputado $deputado, User $ator): void
    {
        $deputado->loadMissing('gabinete');
        $gabinete = $deputado->gabinete;

        // Coleta ANTES do delete: a cascata do DB apaga as linhas, então depois
        // do delete não haveria mais como enumerar nem os caminhos em disco nem
        // a assinatura a cancelar. O cancelamento HTTP (I/O de rede) e a remoção
        // de arquivos ficam FORA da transação — ambos best-effort/reconciliáveis
        // e não devem nem prender a transação nem deixar estado inconsistente se
        // o delete reverter (ex.: assinatura cancelada no gateway, deputado vivo).
        $subscriptionId = $gabinete?->gateway_subscription_id;
        $gabineteId = $gabinete?->id;

        $instrumentoPaths = Acao::where('deputado_id', $deputado->id)
            ->whereNotNull('instrumento_path')
            ->pluck('instrumento_path');

        $exportFilenames = $deputado->exports()->pluck('filename')->filter()->values();
        $importFilenames = $deputado->imports()->pluck('filename')->filter()->values();

        DB::transaction(function () use ($deputado, $gabinete, $ator) {
            // a. revoga os tokens Sanctum de TODOS os usuários do gabinete —
            //    inclusive soft-deleted (senão seus tokens viram lixo órfão).
            foreach ($deputado->users()->withTrashed()->get() as $usuario) {
                $usuario->tokens()->delete();
            }

            // b. tombstone de exclusão SEMPRE (append-only, durável em banco).
            //    Reaproveita claim_auditorias: mesmo um deputado manual (sem
            //    claim prévio) deixa um rastro com ator + título + timestamp,
            //    independente do Log::info em arquivo (mutável). `revisor_id`
            //    (nullOnDelete) sobrevive à cascata; `gabinete_id`/`user_id`
            //    ficam null de propósito — o gabinete some no mesmo delete.
            ClaimAuditoria::create([
                'user_id' => null,
                'gabinete_id' => null,
                'titulo_reivindicado' => $deputado->titulo_eleitoral,
                'plano' => $gabinete?->plano?->value ?? 'indefinido',
                'decisao' => 'deputado_excluido',
                'revisor_id' => $ator->id,
                'decidido_em' => now(),
            ]);

            // c. rastro forense adicional em log (complementa o tombstone).
            Log::info('Deputado excluído (hard delete) pelo super_admin.', [
                'ator_id' => $ator->id,
                'ator_email' => $ator->email,
                'deputado_id' => $deputado->id,
                'titulo_eleitoral' => $deputado->titulo_eleitoral,
                'gabinete_id' => $gabinete?->id,
                'excluido_em' => now()->toIso8601String(),
            ]);

            // d. hard delete do agregado — dispara a cascata de FKs.
            $deputado->delete();
        });

        // Pós-commit (fora da transação): cancelamento no gateway + arquivos.
        // Best-effort; se falharem, nada no banco é revertido.
        $this->asaas->cancelarAssinaturaSeguro(
            $subscriptionId,
            ['gabinete_id' => $gabineteId, 'contexto' => 'exclusao_deputado'],
        );

        $this->removerArquivos($instrumentoPaths, $exportFilenames, $importFilenames);
    }

    /**
     * @param  Collection<int, string>  $instrumentoPaths  caminhos no disco `public`
     * @param  Collection<int, string>  $exportFilenames  nomes em storage/app/exports
     * @param  Collection<int, string>  $importFilenames  nomes em storage/app/temp
     */
    private function removerArquivos(
        Collection $instrumentoPaths,
        Collection $exportFilenames,
        Collection $importFilenames,
    ): void {
        $public = Storage::disk('public');
        foreach ($instrumentoPaths as $path) {
            if ($path && $public->exists($path)) {
                $public->delete($path);
            }
        }

        $local = Storage::disk('local');

        foreach ($exportFilenames as $filename) {
            $path = 'exports/'.$filename;
            if ($local->exists($path)) {
                $local->delete($path);
            }
        }

        foreach ($importFilenames as $filename) {
            $path = 'temp/'.$filename;
            if ($local->exists($path)) {
                $local->delete($path);
            }
        }
    }
}
