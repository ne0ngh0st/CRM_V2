<?php

namespace Tests\Feature;

use App\Models\Lead;
use App\Models\User;
use App\Models\VendedorPerfil;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Cadastro de cliente: CNPJ que já é lead puxa os dados do lead para o formulário.
 *
 * ⚠️ Com escopo do vendedor (ao contrário do "Quem cuida do cliente?"): a resposta traz
 * telefone, e-mail e endereço do lead.
 */
class CadastroClienteLeadPorCnpjTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    private function vendedor(string $cod): User
    {
        $user = User::factory()->create();
        $user->assignRole('vendedor');
        VendedorPerfil::create(['user_id' => $user->id, 'cod_vendedor' => $cod]);

        return $user;
    }

    private function lead(array $extra = []): Lead
    {
        return Lead::create(array_merge([
            'origem' => 'manual',
            'cod_vendedor' => '010617',
            'nome' => 'Contato Fulano',
            'razao_social' => 'KNTT COMERCIO LTDA',
            'nome_fantasia' => 'KNTT',
            'cnpj' => '16.729.628/0001-62',
            'telefone' => '(11) 3278-9011',
            'email' => 'compras@kntt.com.br',
            'endereco' => 'Rua das Flores, 100',
            'cidade' => 'São Paulo',
            'estado' => 'sp',
            'status' => 'ativo',
            'etapa' => 'novo',
        ], $extra));
    }

    #[Test]
    public function test_cnpj_de_lead_devolve_os_campos_com_as_chaves_do_formulario(): void
    {
        $this->lead();

        $this->actingAs($this->vendedor('010617'))
            ->getJson(route('cadastros.leadPorCnpj', ['cnpj' => '16729628000162']))
            ->assertOk()
            ->assertJsonPath('lead.nome', 'KNTT COMERCIO LTDA')
            ->assertJsonPath('lead.campos', [
                'razao_social' => 'KNTT COMERCIO LTDA',
                'nome_fantasia' => 'KNTT',
                'telefone' => '(11) 3278-9011',
                'email' => 'compras@kntt.com.br',
                'endereco' => 'Rua das Flores, 100',
                'municipio' => 'São Paulo',
                'estado' => 'SP',
            ]);
    }

    #[Test]
    public function test_acha_lead_gravado_so_com_digitos(): void
    {
        $this->lead(['cnpj' => '16729628000162']);

        $this->actingAs($this->vendedor('010617'))
            ->getJson(route('cadastros.leadPorCnpj', ['cnpj' => '16729628000162']))
            ->assertJsonPath('lead.nome', 'KNTT COMERCIO LTDA');
    }

    #[Test]
    public function test_campo_vazio_e_uf_invalida_nao_vao_para_o_formulario(): void
    {
        $this->lead(['email' => null, 'estado' => 'XX']);

        $campos = $this->actingAs($this->vendedor('010617'))
            ->getJson(route('cadastros.leadPorCnpj', ['cnpj' => '16729628000162']))
            ->json('lead.campos');

        $this->assertArrayNotHasKey('email', $campos);
        $this->assertArrayNotHasKey('estado', $campos);
    }

    #[Test]
    public function test_lead_de_outra_carteira_nao_aparece(): void
    {
        $this->lead();

        $this->actingAs($this->vendedor('999999'))
            ->getJson(route('cadastros.leadPorCnpj', ['cnpj' => '16729628000162']))
            ->assertOk()
            ->assertJsonPath('lead', null);
    }

    #[Test]
    public function test_admin_ve_lead_de_qualquer_carteira(): void
    {
        $this->lead();
        $admin = User::factory()->create();
        $admin->assignRole('admin');

        $this->actingAs($admin)
            ->getJson(route('cadastros.leadPorCnpj', ['cnpj' => '16729628000162']))
            ->assertJsonPath('lead.nome', 'KNTT COMERCIO LTDA');
    }

    #[Test]
    public function test_lead_excluido_e_cnpj_desconhecido_nao_devolvem_nada(): void
    {
        $this->lead(['status' => 'excluido']);
        $vendedor = $this->vendedor('010617');

        $this->actingAs($vendedor)
            ->getJson(route('cadastros.leadPorCnpj', ['cnpj' => '16729628000162']))
            ->assertJsonPath('lead', null);

        $this->actingAs($vendedor)
            ->getJson(route('cadastros.leadPorCnpj', ['cnpj' => '11222333000181']))
            ->assertJsonPath('lead', null);
    }

    #[Test]
    public function test_cnpj_incompleto_nao_casa_a_rota(): void
    {
        $this->actingAs($this->vendedor('010617'))
            ->getJson('/cadastros/lead-por-cnpj/1672962800')
            ->assertNotFound();
    }
}
