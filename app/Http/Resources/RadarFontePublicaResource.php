<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class RadarFontePublicaResource extends JsonResource
{
    /**
     * Shape ENXUTO da fonte para o painel do gabinete (transparência: "de onde
     * vêm as notícias"). Diferente do RadarFonteResource do super_admin, NÃO
     * expõe saúde/erros da coleta (ultimo_erro, ultimo_sucesso_em) nem os flags
     * de curadoria (ativo/bloqueada) — só o que o gabinete precisa para exibir
     * e linkar a fonte. O domínio alimenta o favicon no front.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'nome' => $this->nome,
            'url_site' => $this->url_site,
            'dominio' => $this->dominio,
            'categoria' => $this->categoria,
            'abrangencia' => $this->abrangencia,
        ];
    }
}
