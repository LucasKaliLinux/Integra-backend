<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * CORREÇÃO DE DADOS (idempotente).
     *
     * Causa-raiz: o backfill `2026_07_23_120006_backfill_gabinetes_cortesia`
     * criou TODO gabinete com `status='ativo'` e `suspensao=NULL` sem olhar
     * `deputados.ativo`. Deputados que já estavam DESATIVADOS antes do upgrade
     * (`deputados.ativo=0`) ficaram com `gabinetes.suspensao=NULL`, quebrando a
     * invariante do novo modelo SaaS:
     *     deputados.ativo=false  ⟺  gabinete.suspensao != null
     *
     * Dois sintomas desse desync:
     *   1. ACESSO indevido — `GabineteStateMachine::acessoLiberado()` libera com
     *      `suspensao===null && status in [Ativo,Trial]`, ignorando
     *      `deputados.ativo`.
     *   2. Toggle "ativar" TRAVADO — `reativar()` é NO-OP quando `suspensao===null`,
     *      então `deputados.ativo` nunca volta a true ("Deputado desativado").
     *
     * Esta migration restaura a invariante aplicando o overlay `suspensao='admin'`
     * nesses gabinetes (replicando o efeito de `suspender('admin')`), sem tocar em
     * `status`. Correção de dados autossuficiente: usa só query builder, NÃO
     * invoca StateMachine/ContaFactory — estável no tempo e segura para rodar em
     * cada ambiente (local/homolog/prod corrige o seu).
     */
    public function up(): void
    {
        // Deputados desativados cujo gabinete está (indevidamente) sem suspensão.
        $deputadosAfetados = DB::table('gabinetes')
            ->join('deputados', 'deputados.id', '=', 'gabinetes.deputado_id')
            ->where('deputados.ativo', false)
            ->whereNull('gabinetes.suspensao')
            ->pluck('gabinetes.deputado_id');

        // Idempotente: na 2ª execução não há mais `suspensao IS NULL` nesse
        // conjunto, então o pluck vem vazio e nada é escrito.
        if ($deputadosAfetados->isEmpty()) {
            return;
        }

        DB::transaction(function () use ($deputadosAfetados) {
            // 1. Aplica o overlay de suspensão administrativa (NÃO mexe em `status`:
            //    é o `suspensao` que bloqueia acesso no novo modelo).
            DB::table('gabinetes')
                ->whereIn('deputado_id', $deputadosAfetados)
                ->whereNull('suspensao')
                ->update([
                    'suspensao' => 'admin',
                    'updated_at' => now(),
                ]);

            // 2. Revoga os tokens Sanctum dos usuários desses deputados — é o que
            //    `suspender('admin')` faria, para não deixar sessão viva de conta
            //    que deveria estar bloqueada. tokenable_type usa o morph class de
            //    User (sem morph map configurado = FQCN 'App\Models\User', igual
            //    ao que o Sanctum gravou).
            $usuariosAfetados = DB::table('users')
                ->whereIn('deputado_id', $deputadosAfetados)
                ->pluck('id');

            if ($usuariosAfetados->isNotEmpty()) {
                DB::table('personal_access_tokens')
                    ->where('tokenable_type', (new User)->getMorphClass())
                    ->whereIn('tokenable_id', $usuariosAfetados)
                    ->delete();
            }
        });
    }

    /**
     * NO-OP intencional: não há como reverter com segurança.
     *
     * Depois do deploy, o toggle "ativar/desativar" do super_admin passa a criar
     * suspensões `'admin'` LEGÍTIMAS (via `suspender('admin')`). Não existe
     * marcador que distinga as suspensões criadas por esta migration das criadas
     * legitimamente pela operação normal. Reverter cegamente (limpar `suspensao`
     * dos gabinetes com `deputados.ativo=0`) re-liberaria contas que DEVEM
     * continuar bloqueadas — e os tokens revogados não têm como ser restaurados.
     * Por isso, deliberadamente, não revertemos.
     */
    public function down(): void
    {
        // Intencionalmente vazio — ver docblock acima.
    }
};
