<?php

namespace Tests\Feature;

use App\Models\Acopio;
use App\Models\Liquidacion;
use App\Models\NotificacionPanel;
use App\Models\Planta;
use App\Models\Proveedor;
use App\Models\ReporteExcel;
use App\Models\User;
use App\Services\ExcelExportService;
use App\Services\LacteoService;
use Carbon\Carbon;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;
use ZipArchive;

class LatExcelPersonalizadoYTablasTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_contador_envia_excel_personalizado_xlsx_y_csv_con_notificacion_verde_descarga_y_revision(): void
    {
        Storage::fake('local');

        $contador = User::where('usuario', 'contador.ricardo')->firstOrFail();
        $admin = User::where('usuario', 'rodrigo')->firstOrFail();
        $encargado = User::where('usuario', 'andres.anta')->firstOrFail();
        $recolector = User::where('usuario', 'javier.ruta')->firstOrFail();
        $encargadoOtraPlanta = User::where('usuario', 'rosaura.chinchero')->firstOrFail();
        $planta = Planta::findOrFail($contador->planta_id);

        $hoy = Carbon::today()->toDateString();
        $xlsxContent = app(ExcelExportService::class)->generarSoloVentasXlsx(
            $planta,
            $hoy,
            $hoy,
            Liquidacion::where('planta_id', $planta->id)->where('tipo', 'venta_producto')->get()
        );
        $this->assertTrue(str_starts_with($xlsxContent, "PK\x03\x04"));

        $archivoXlsx = UploadedFile::fake()->createWithContent('Conciliación Ventas Q1.xlsx', $xlsxContent);

        $this->actingAs($contador)
            ->post('/panel/reportes-excel/enviar-personalizado', [
                'destinatario_id' => $admin->id,
                'archivo_excel' => $archivoXlsx,
                'notas' => 'Cuadre semanal validado',
            ])
            ->assertRedirect()
            ->assertSessionHas('exito');

        $reporteXlsx = ReporteExcel::where('destinatario_id', $admin->id)
            ->where('tipo_reporte', 'excel_personalizado')
            ->latest('id')
            ->firstOrFail();

        $this->assertSame($contador->id, $reporteXlsx->remitente_id);
        $this->assertSame($planta->id, $reporteXlsx->planta_id);
        $this->assertSame('excel_personalizado', $reporteXlsx->tipo_reporte);
        $this->assertSame('enviado', $reporteXlsx->estado);
        $this->assertStringStartsWith('reportes_excel/personalizados/', $reporteXlsx->ruta_archivo);
        $this->assertStringEndsWith('.xlsx', $reporteXlsx->ruta_archivo);
        Storage::disk('local')->assertExists($reporteXlsx->ruta_archivo);
        $this->assertSame($xlsxContent, Storage::disk('local')->get($reporteXlsx->ruta_archivo));

        $notifAdmin = NotificacionPanel::where('tipo', 'comunicacion_contable')
            ->where('destinatario_id', $admin->id)
            ->latest('id')
            ->firstOrFail();
        $this->assertSame('verde', $notifAdmin->color_tema);
        $this->assertTrue($notifAdmin->alcance_global);

        $this->actingAs($admin)
            ->getJson('/panel/notificaciones/poll')
            ->assertOk()
            ->assertJsonFragment([
                'id' => $notifAdmin->id,
                'color_tema' => 'verde',
            ]);

        foreach ([$encargado, $recolector] as $ajeno) {
            $idsAjeno = array_column(
                $this->actingAs($ajeno)->getJson('/panel/notificaciones/poll')->assertOk()->json('items'),
                'id'
            );
            $this->assertNotContains($notifAdmin->id, $idsAjeno);
        }

        $descargaXlsx = $this->actingAs($admin)
            ->get("/panel/reportes-excel/{$reporteXlsx->id}/descargar");

        $descargaXlsx->assertOk();
        $descargaXlsx->assertHeader('Content-Type', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        $descargaXlsx->assertHeader('Content-Disposition', 'attachment; filename="Conciliaci_n_Ventas_Q1.xlsx"');
        $descargaXlsx->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame($xlsxContent, $descargaXlsx->getContent());
        $this->assertNotNull($reporteXlsx->fresh()->leido_at);

        $this->actingAs($recolector)
            ->get("/panel/reportes-excel/{$reporteXlsx->id}/descargar")
            ->assertForbidden();

        $this->actingAs($encargadoOtraPlanta)
            ->get("/panel/reportes-excel/{$reporteXlsx->id}/descargar")
            ->assertNotFound();

        $this->actingAs($admin)
            ->post("/panel/reportes-excel/{$reporteXlsx->id}/revisar")
            ->assertRedirect()
            ->assertSessionHas('exito');

        $this->assertSame('revisado', $reporteXlsx->fresh()->estado);

        $notifRevisionXlsx = NotificacionPanel::where('tipo', 'comunicacion_contable')
            ->where('destinatario_id', $contador->id)
            ->latest('id')
            ->firstOrFail();
        $this->assertSame('verde', $notifRevisionXlsx->color_tema);
        $this->assertSame($reporteXlsx->id, $notifRevisionXlsx->datos['reporte_id'] ?? null);

        $this->actingAs($contador)
            ->getJson('/panel/notificaciones/poll')
            ->assertOk()
            ->assertJsonFragment([
                'id' => $notifRevisionXlsx->id,
                'color_tema' => 'verde',
            ]);

        $csvContent = "Fecha,Producto,Total\n{$hoy},Queso andino,420.50\n";
        $archivoCsv = UploadedFile::fake()->createWithContent('resumen_caja.csv', $csvContent);

        $this->actingAs($contador)
            ->post('/panel/reportes-excel/enviar-personalizado', [
                'destinatario_id' => $encargado->id,
                'archivo_excel' => $archivoCsv,
                'notas' => 'Resumen CSV diario',
            ])
            ->assertRedirect()
            ->assertSessionHas('exito');

        $reporteCsv = ReporteExcel::where('destinatario_id', $encargado->id)
            ->where('tipo_reporte', 'excel_personalizado')
            ->latest('id')
            ->firstOrFail();

        $this->assertStringStartsWith('reportes_excel/personalizados/', $reporteCsv->ruta_archivo);
        $this->assertStringEndsWith('.csv', $reporteCsv->ruta_archivo);
        Storage::disk('local')->assertExists($reporteCsv->ruta_archivo);
        $this->assertSame($csvContent, Storage::disk('local')->get($reporteCsv->ruta_archivo));

        $notifEncargado = NotificacionPanel::where('tipo', 'comunicacion_contable')
            ->where('destinatario_id', $encargado->id)
            ->latest('id')
            ->firstOrFail();
        $this->assertSame('verde', $notifEncargado->color_tema);

        $this->actingAs($encargado)
            ->getJson('/panel/notificaciones/poll')
            ->assertOk()
            ->assertJsonFragment([
                'id' => $notifEncargado->id,
                'color_tema' => 'verde',
            ]);

        $descargaCsv = $this->actingAs($encargado)
            ->get("/panel/reportes-excel/{$reporteCsv->id}/descargar");

        $descargaCsv->assertOk();
        $descargaCsv->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $descargaCsv->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertSame($csvContent, $descargaCsv->getContent());

        $this->actingAs($encargado)
            ->post("/panel/reportes-excel/{$reporteCsv->id}/revisar")
            ->assertRedirect()
            ->assertSessionHas('exito');

        $this->assertSame('revisado', $reporteCsv->fresh()->estado);

        $notifRevisionCsv = NotificacionPanel::where('tipo', 'comunicacion_contable')
            ->where('destinatario_id', $contador->id)
            ->latest('id')
            ->firstOrFail();
        $this->assertSame('verde', $notifRevisionCsv->color_tema);
        $this->assertSame($reporteCsv->id, $notifRevisionCsv->datos['reporte_id'] ?? null);

        $this->actingAs($contador)
            ->getJson('/panel/notificaciones/poll')
            ->assertOk()
            ->assertJsonFragment([
                'id' => $notifRevisionCsv->id,
                'color_tema' => 'verde',
            ]);
    }

    #[TestWith(['shell.php', '<?php echo "evil"; ?>'])]
    #[TestWith(['programa.exe', "MZ\x90\x00\x03\x00\x00\x00"])]
    #[TestWith(['falso.xlsx', 'Contenido plano sin firma PKZIP'])]
    #[TestWith(['inyeccion.csv', "<?php system('id'); ?>"])]
    #[TestWith(['xss.csv', '<script>alert(1)</script>'])]
    public function test_excel_personalizado_rechaza_extension_o_firma_invalida(string $nombreArchivo, string $contenido): void
    {
        Storage::fake('local');

        $contador = User::where('usuario', 'contador.ricardo')->firstOrFail();
        $encargado = User::where('usuario', 'andres.anta')->firstOrFail();
        $archivo = UploadedFile::fake()->createWithContent($nombreArchivo, $contenido);

        $response = $this->actingAs($contador)
            ->from('/panel')
            ->post('/panel/reportes-excel/enviar-personalizado', [
                'destinatario_id' => $encargado->id,
                'archivo_excel' => $archivo,
            ]);

        $response->assertRedirect('/panel');
        $response->assertSessionHasErrors('archivo_excel');
        $this->assertSame(0, ReporteExcel::where('tipo_reporte', 'excel_personalizado')->count());
        $this->assertSame([], Storage::disk('local')->allFiles('reportes_excel/personalizados'));
    }

    public function test_excel_personalizado_rechaza_otra_planta_autoenvio_y_rol_no_autorizado(): void
    {
        Storage::fake('local');

        $contador = User::where('usuario', 'contador.ricardo')->firstOrFail();
        $encargadoOtraPlanta = User::where('usuario', 'rosaura.chinchero')->firstOrFail();
        $recolector = User::where('usuario', 'javier.ruta')->firstOrFail();
        $admin = User::where('usuario', 'rodrigo')->firstOrFail();

        $csvValido = "Fecha,Detalle,Monto\n2026-12-01,Venta,100.00\n";

        $this->post('/panel/reportes-excel/enviar-personalizado', [
            'destinatario_id' => $admin->id,
            'archivo_excel' => UploadedFile::fake()->createWithContent('invitado.csv', $csvValido),
        ])->assertRedirect('/login');

        $this->actingAs($contador)
            ->from('/panel')
            ->post('/panel/reportes-excel/enviar-personalizado', [
                'destinatario_id' => $encargadoOtraPlanta->id,
                'archivo_excel' => UploadedFile::fake()->createWithContent('otra_planta.csv', $csvValido),
            ])
            ->assertRedirect('/panel')
            ->assertSessionHasErrors('destinatario_id');

        $this->actingAs($contador)
            ->from('/panel')
            ->post('/panel/reportes-excel/enviar-personalizado', [
                'destinatario_id' => $contador->id,
                'archivo_excel' => UploadedFile::fake()->createWithContent('autoenvio.csv', $csvValido),
            ])
            ->assertRedirect('/panel')
            ->assertSessionHasErrors('destinatario_id');

        $this->actingAs($recolector)
            ->post('/panel/reportes-excel/enviar-personalizado', [
                'destinatario_id' => $admin->id,
                'archivo_excel' => UploadedFile::fake()->createWithContent('no_autorizado.csv', $csvValido),
            ])
            ->assertForbidden();

        $this->assertSame(0, ReporteExcel::where('tipo_reporte', 'excel_personalizado')->count());
        $this->assertSame([], Storage::disk('local')->allFiles('reportes_excel/personalizados'));
    }

    public function test_leche_descartada_excluida_de_top_productores_dashboard_y_ranking_plantas(): void
    {
        $admin = User::where('usuario', 'rodrigo')->firstOrFail();
        $planta = Planta::create([
            'codigo' => 'PLT-DSC',
            'nombre' => 'Planta Control Descarte',
            'ubicacion' => 'Anta · Cusco',
            'precio_litro' => 1.80,
            'activa' => true,
        ]);

        $provA = Proveedor::create([
            'planta_id' => $planta->id,
            'codigo' => 'DSC-01',
            'nombre' => 'Productor Alfa',
            'sector' => 'Sector A',
            'activo' => true,
        ]);
        $provB = Proveedor::create([
            'planta_id' => $planta->id,
            'codigo' => 'DSC-02',
            'nombre' => 'Productor Beta',
            'sector' => 'Sector B',
            'activo' => true,
        ]);
        $provSoloDescarte = Proveedor::create([
            'planta_id' => $planta->id,
            'codigo' => 'DSC-03',
            'nombre' => 'Productor Solo Descartada',
            'sector' => 'Sector C',
            'activo' => true,
        ]);

        $hoy = Carbon::today()->toDateString();
        $ayer = Carbon::yesterday()->toDateString();

        $crearAcopio = function (Proveedor $prov, string $fecha, float $litros, string $calidad) use ($planta, $admin): void {
            Acopio::create([
                'planta_id' => $planta->id,
                'proveedor_id' => $prov->id,
                'registrado_por' => $admin->id,
                'uuid_offline' => (string) Str::uuid(),
                'fecha' => $fecha,
                'hora' => '06:30:00',
                'litros' => $litros,
                'precio_litro' => 1.80,
                'metodo' => 'manual',
                'calidad' => $calidad,
                'destino' => $calidad === 'descartada' ? 'descartada' : ($calidad === 'acida' ? 'quesillo_4_dias' : 'queso_yogur'),
            ]);
        };

        $crearAcopio($provA, $hoy, 60.0, 'buena');
        $crearAcopio($provA, $hoy, 240.0, 'descartada');
        $crearAcopio($provB, $hoy, 40.0, 'acida');
        $crearAcopio($provSoloDescarte, $hoy, 110.0, 'descartada');
        $crearAcopio($provA, $ayer, 150.0, 'descartada');

        $service = app(LacteoService::class);
        $stats = $service->obtenerEstadisticas($planta->id, $hoy, $hoy, true);

        $this->assertSame(100.0, $stats['totales_planta']['litros_periodo']);
        $this->assertSame(350.0, $stats['calidad']['descartada_litros']);
        $this->assertCount(2, $stats['top_productores']);
        $this->assertSame(60.0, $stats['top_productores'][0]->litros);
        $this->assertSame(60.0, $stats['top_productores'][0]->porcentaje);
        $this->assertSame(40.0, $stats['top_productores'][1]->litros);
        $this->assertSame(40.0, $stats['top_productores'][1]->porcentaje);

        foreach ($stats['top_productores'] as $topRow) {
            $this->assertLessThanOrEqual(100.0, $topRow->porcentaje);
            $this->assertNotSame('DSC-03', $topRow->codigo);
        }

        $rankingStats = $stats['ranking_plantas']->firstWhere('planta_id', $planta->id);
        $this->assertNotNull($rankingStats);
        $this->assertSame(100.0, $rankingStats->litros_acopiados);
        $this->assertSame(2, $rankingStats->num_entregas);

        $dash = $service->obtenerDatosDashboard($planta->id, 'hoy', true);

        $this->assertSame(100.0, $dash['kpis']['litros']['valor']);
        $this->assertSame(2, $dash['kpis']['litros']['entregas']);
        $this->assertSame(100.0, $dash['kpis']['litros']['delta_pct']);
        $this->assertCount(2, $dash['top_productores']);
        $this->assertSame(60.0, $dash['top_productores'][0]->porcentaje);
        $this->assertSame(40.0, $dash['top_productores'][1]->porcentaje);

        $rankingDash = $dash['ranking_plantas']->firstWhere('planta_id', $planta->id);
        $this->assertNotNull($rankingDash);
        $this->assertSame(100.0, $rankingDash->litros_acopiados);
    }

    public function test_liquidacion_grid_preserva_litros_con_dos_decimales_al_editar_precio_o_estado(): void
    {
        $admin = User::where('usuario', 'rodrigo')->firstOrFail();
        $planta = Planta::findOrFail($admin->planta_id);
        $prov = Proveedor::create([
            'planta_id' => $planta->id,
            'codigo' => 'FRAC-01',
            'nombre' => 'Productor Dos Decimales',
            'sector' => 'Anta',
            'activo' => true,
        ]);

        $hoy = Carbon::today();
        $desde = $hoy->day <= 15
            ? $hoy->copy()->startOfMonth()->toDateString()
            : $hoy->copy()->startOfMonth()->addDays(15)->toDateString();
        $hasta = $hoy->day <= 15
            ? $hoy->copy()->startOfMonth()->addDays(14)->toDateString()
            : $hoy->copy()->endOfMonth()->toDateString();

        Acopio::create([
            'planta_id' => $planta->id,
            'proveedor_id' => $prov->id,
            'registrado_por' => $admin->id,
            'uuid_offline' => (string) Str::uuid(),
            'fecha' => $hoy->toDateString(),
            'hora' => '06:15:00',
            'litros' => 12.25,
            'precio_litro' => 1.65,
            'metodo' => 'manual',
            'calidad' => 'buena',
            'destino' => 'queso_yogur',
        ]);

        $panel = $this->actingAs($admin)->get('/panel?'.http_build_query([
            'liq_desde' => $desde,
            'liq_hasta' => $hasta,
            'liq_proveedor_id' => $prov->id,
        ]));
        $panel->assertOk();
        $panel->assertSee('value="12.25"', false);
        $panel->assertDontSee('value="12.3"', false);

        $this->actingAs($admin)->put('/panel/finanzas/liquidacion-grid', [
            'fecha_desde' => $desde,
            'fecha_hasta' => $hasta,
            'filas' => [[
                'proveedor_id' => $prov->id,
                'litros' => '12.25',
                'precio_litro' => 2.10,
                'adelantos' => 0.00,
                'estado_pago' => 'pagado',
            ]],
        ])->assertRedirect();

        $quincena = Liquidacion::where('planta_id', $planta->id)
            ->where('proveedor_id', $prov->id)
            ->where('tipo', 'quincena')
            ->latest('id')
            ->firstOrFail();

        $this->assertNull($quincena->canal_referencia);
        $this->assertSame(12.25, $quincena->litros);
        $this->assertSame(2.10, $quincena->precio_unitario);
        $this->assertSame(25.73, $quincena->monto);
        $this->assertSame('pagado', $quincena->estado_pago);

        $datos = $this->actingAs($admin)->getJson('/panel/finanzas/liquidacion-datos?'.http_build_query([
            'liq_desde' => $desde,
            'liq_hasta' => $hasta,
            'liq_proveedor_id' => $prov->id,
        ]))->assertOk()->json();

        $this->assertSame(12.25, (float) $datos['filas'][0]['litros']);
        $this->assertSame(25.73, (float) $datos['filas'][0]['bruto']);

        Acopio::create([
            'planta_id' => $planta->id,
            'proveedor_id' => $prov->id,
            'registrado_por' => $admin->id,
            'uuid_offline' => (string) Str::uuid(),
            'fecha' => $hoy->toDateString(),
            'hora' => '07:30:00',
            'litros' => 5.00,
            'precio_litro' => 2.10,
            'metodo' => 'manual',
            'calidad' => 'buena',
            'destino' => 'queso_yogur',
        ]);

        $datosActualizados = $this->actingAs($admin)->getJson('/panel/finanzas/liquidacion-datos?'.http_build_query([
            'liq_desde' => $desde,
            'liq_hasta' => $hasta,
            'liq_proveedor_id' => $prov->id,
        ]))->assertOk()->json();

        $this->assertSame(17.25, (float) $datosActualizados['filas'][0]['litros']);
    }

    public function test_liquidacion_sincronizar_respeta_filtros_post_body_sin_caer_en_quincena_actual(): void
    {
        $admin = User::where('usuario', 'rodrigo')->firstOrFail();
        $planta = Planta::findOrFail($admin->planta_id);
        $provA = Proveedor::where('planta_id', $planta->id)->where('codigo', 'PRV-01')->firstOrFail();
        $provB = Proveedor::where('planta_id', $planta->id)->where('codigo', 'PRV-02')->firstOrFail();

        $mesPasado = Carbon::today()->subMonthNoOverflow();
        $histDesde = $mesPasado->copy()->startOfMonth()->toDateString();
        $histHasta = $mesPasado->copy()->startOfMonth()->addDays(14)->toDateString();
        $histFecha = $mesPasado->copy()->startOfMonth()->addDays(4)->toDateString();
        $hoy = Carbon::today()->toDateString();

        Acopio::create([
            'planta_id' => $planta->id,
            'proveedor_id' => $provA->id,
            'registrado_por' => $admin->id,
            'uuid_offline' => (string) Str::uuid(),
            'fecha' => $histFecha,
            'hora' => '06:20:00',
            'litros' => 44.50,
            'precio_litro' => 2.00,
            'metodo' => 'manual',
            'calidad' => 'buena',
            'destino' => 'queso_yogur',
        ]);

        Acopio::create([
            'planta_id' => $planta->id,
            'proveedor_id' => $provB->id,
            'registrado_por' => $admin->id,
            'uuid_offline' => (string) Str::uuid(),
            'fecha' => $histFecha,
            'hora' => '06:45:00',
            'litros' => 30.00,
            'precio_litro' => 2.00,
            'metodo' => 'manual',
            'calidad' => 'buena',
            'destino' => 'queso_yogur',
        ]);

        $quincenaHistA = Liquidacion::create([
            'planta_id' => $planta->id,
            'proveedor_id' => $provA->id,
            'fecha' => $histHasta,
            'tipo' => 'quincena',
            'concepto' => "Liquidación {$histDesde} al {$histHasta}",
            'canal_referencia' => 'manual_litros',
            'litros' => 99.00,
            'cantidad_unidades' => 0,
            'precio_unitario' => 2.00,
            'monto' => 198.00,
            'comision' => 0.00,
            'descontado' => true,
            'estado_pago' => 'pendiente',
        ]);

        $quincenaHistB = Liquidacion::create([
            'planta_id' => $planta->id,
            'proveedor_id' => $provB->id,
            'fecha' => $histHasta,
            'tipo' => 'quincena',
            'concepto' => "Liquidación {$histDesde} al {$histHasta}",
            'canal_referencia' => 'manual_litros',
            'litros' => 88.00,
            'cantidad_unidades' => 0,
            'precio_unitario' => 2.00,
            'monto' => 176.00,
            'comision' => 0.00,
            'descontado' => true,
            'estado_pago' => 'pendiente',
        ]);

        $quincenaActualA = Liquidacion::create([
            'planta_id' => $planta->id,
            'proveedor_id' => $provA->id,
            'fecha' => $hoy,
            'tipo' => 'quincena',
            'concepto' => 'Liquidación quincena actual manual',
            'canal_referencia' => 'manual_litros',
            'litros' => 77.00,
            'cantidad_unidades' => 0,
            'precio_unitario' => 2.00,
            'monto' => 154.00,
            'comision' => 0.00,
            'descontado' => true,
            'estado_pago' => 'pendiente',
        ]);

        $response = $this->actingAs($admin)->postJson('/panel/finanzas/liquidacion-sincronizar', [
            'liq_desde' => $histDesde,
            'liq_hasta' => $histHasta,
            'liq_proveedor_id' => $provA->id,
        ]);

        $response->assertOk();
        $json = $response->json();

        $this->assertSame($histDesde, $json['desde']);
        $this->assertSame($histHasta, $json['hasta']);
        $this->assertCount(1, $json['filas']);
        $this->assertSame($provA->id, $json['filas'][0]['proveedor_id']);
        $this->assertSame(44.5, (float) $json['filas'][0]['litros']);

        $freshHistA = $quincenaHistA->fresh();
        $this->assertNull($freshHistA->canal_referencia);
        $this->assertSame(44.5, $freshHistA->litros);
        $this->assertSame(2.0, $freshHistA->precio_unitario);

        $freshHistB = $quincenaHistB->fresh();
        $this->assertSame('manual_litros', $freshHistB->canal_referencia);
        $this->assertSame(88.0, $freshHistB->litros);

        $freshActualA = $quincenaActualA->fresh();
        $this->assertSame('manual_litros', $freshActualA->canal_referencia);
        $this->assertSame(77.0, $freshActualA->litros);
    }

    public function test_ventas_y_sueldos_no_se_truncan_entre_si_cuando_superan_120_filas(): void
    {
        $admin = User::where('usuario', 'rodrigo')->firstOrFail();
        $plantaId = $admin->planta_id;
        $fechaVentaAntigua = Carbon::today()->subDays(12)->toDateString();
        $fechaSueldos = Carbon::today()->toDateString();
        $ahora = Carbon::now()->toDateTimeString();

        $ventaA = Liquidacion::create([
            'planta_id' => $plantaId,
            'proveedor_id' => null,
            'fecha' => $fechaVentaAntigua,
            'tipo' => 'venta_producto',
            'producto_categoria' => 'queso_andino',
            'canal_referencia' => 'feria_local',
            'concepto' => 'Venta Antigua No Truncada Alpha',
            'litros' => 0,
            'cantidad_unidades' => 10,
            'precio_unitario' => 22.00,
            'monto' => 220.00,
            'comision' => 0.00,
            'descontado' => true,
        ]);

        $ventaB = Liquidacion::create([
            'planta_id' => $plantaId,
            'proveedor_id' => null,
            'fecha' => $fechaVentaAntigua,
            'tipo' => 'venta_producto',
            'producto_categoria' => 'yogur_natural',
            'canal_referencia' => 'tienda_bodega',
            'concepto' => 'Venta Antigua No Truncada Beta',
            'litros' => 0,
            'cantidad_unidades' => 8,
            'precio_unitario' => 15.00,
            'monto' => 120.00,
            'comision' => 0.00,
            'descontado' => true,
        ]);

        $sueldosBatch = [];
        for ($i = 1; $i <= 125; $i++) {
            $sueldosBatch[] = [
                'planta_id' => $plantaId,
                'proveedor_id' => null,
                'fecha' => $fechaSueldos,
                'tipo' => 'sueldo_personal',
                'producto_categoria' => null,
                'canal_referencia' => null,
                'concepto' => "Jornal diario masivo #{$i}",
                'litros' => 0,
                'cantidad_unidades' => 1,
                'precio_unitario' => 50.00,
                'monto' => 50.00,
                'comision' => 0.00,
                'descontado' => true,
                'estado_pago' => 'pagado',
                'created_at' => $ahora,
                'updated_at' => $ahora,
            ];
        }
        Liquidacion::insert($sueldosBatch);

        $panel = $this->actingAs($admin)->get('/panel');

        $panel->assertOk();
        $panel->assertViewHas('sueldosMovimientos', fn ($col): bool => $col->count() === 120);
        $panel->assertViewHas('ventasMovimientos', fn ($col): bool => $col->contains('id', $ventaA->id)
            && $col->contains('id', $ventaB->id));
        $panel->assertSee('Venta Antigua No Truncada Alpha');
        $panel->assertSee('Venta Antigua No Truncada Beta');
    }

    public function test_excel_estilos_enteros_15_cantidad_cero_y_balance_hoja_3_excluye_quincena(): void
    {
        $admin = User::where('usuario', 'rodrigo')->firstOrFail();
        $planta = Planta::create([
            'codigo' => 'PLT-EXL',
            'nombre' => 'Planta Excel Auditada',
            'ubicacion' => 'Cusco',
            'precio_litro' => 2.00,
            'activa' => true,
        ]);
        $prov = Proveedor::create([
            'planta_id' => $planta->id,
            'codigo' => 'EXL-01',
            'nombre' => 'Productor Balance Limpio',
            'sector' => 'Anta',
            'activo' => true,
        ]);

        $hoy = Carbon::today();
        $hoyIso = $hoy->toDateString();
        $desde = $hoy->day <= 15
            ? $hoy->copy()->startOfMonth()->toDateString()
            : $hoy->copy()->startOfMonth()->addDays(15)->toDateString();
        $hasta = $hoy->day <= 15
            ? $hoy->copy()->startOfMonth()->addDays(14)->toDateString()
            : $hoy->copy()->endOfMonth()->toDateString();

        Acopio::create([
            'planta_id' => $planta->id,
            'proveedor_id' => $prov->id,
            'registrado_por' => $admin->id,
            'uuid_offline' => (string) Str::uuid(),
            'fecha' => $hoyIso,
            'hora' => '06:30:00',
            'litros' => 20.0,
            'precio_litro' => 2.00,
            'metodo' => 'manual',
            'calidad' => 'buena',
            'destino' => 'queso_yogur',
        ]);

        $this->actingAs($admin)
            ->withSession(['planta_activa_id' => $planta->id])
            ->put('/panel/finanzas/liquidacion-grid', [
                'fecha_desde' => $desde,
                'fecha_hasta' => $hasta,
                'filas' => [[
                    'proveedor_id' => $prov->id,
                    'litros' => '20.00',
                    'precio_litro' => 2.00,
                    'adelantos' => 0.00,
                    'estado_pago' => 'pagado',
                ]],
            ])
            ->assertRedirect();

        Liquidacion::create([
            'planta_id' => $planta->id,
            'proveedor_id' => null,
            'fecha' => $hoyIso,
            'tipo' => 'venta_producto',
            'producto_categoria' => 'queso_andino',
            'canal_referencia' => 'feria_local',
            'concepto' => 'Venta global cero unidades',
            'litros' => 0,
            'cantidad_unidades' => 0,
            'precio_unitario' => null,
            'monto' => 150.00,
            'comision' => 0.00,
            'descontado' => true,
        ]);

        Liquidacion::create([
            'planta_id' => $planta->id,
            'proveedor_id' => null,
            'fecha' => $hoyIso,
            'tipo' => 'gasto_operativo',
            'concepto' => 'Gasto operativo sin unidades',
            'litros' => 0,
            'cantidad_unidades' => 0,
            'precio_unitario' => null,
            'monto' => 35.00,
            'comision' => 0.00,
            'descontado' => true,
        ]);

        $ventasBytes = $this->actingAs($admin)
            ->withSession(['planta_activa_id' => $planta->id])
            ->get('/panel/exportar-excel?solo=ventas')
            ->assertOk()
            ->getContent();

        $sueldosBytes = $this->actingAs($admin)
            ->withSession(['planta_activa_id' => $planta->id])
            ->get('/panel/exportar-excel?solo=sueldos')
            ->assertOk()
            ->getContent();

        foreach ([$ventasBytes, $sueldosBytes] as $idx => $bytes) {
            $tmp = tempnam(sys_get_temp_dir(), 'lat_xls_'.$idx.'_');
            $this->assertNotFalse($tmp);
            file_put_contents($tmp, $bytes);
            $zip = new ZipArchive;
            $this->assertTrue($zip->open($tmp) === true);

            try {
                $styles = (string) $zip->getFromName('xl/styles.xml');
                $sheet1 = html_entity_decode((string) $zip->getFromName('xl/worksheets/sheet1.xml'), ENT_XML1 | ENT_QUOTES, 'UTF-8');

                $this->assertStringContainsString('<numFmt numFmtId="166" formatCode="#,##0"/>', $styles);
                $this->assertStringContainsString('<c r="E5" s="13"><v>0</v></c>', $sheet1);
                $this->assertStringContainsString('<c r="E6" s="15"><f>SUM(E5:E5)</f><v>0</v></c>', $sheet1);
                $this->assertStringNotContainsString('<c r="E6" s="12">', $sheet1);
            } finally {
                $zip->close();
                @unlink($tmp);
            }
        }

        $balanceBytes = $this->actingAs($admin)
            ->withSession(['planta_activa_id' => $planta->id])
            ->get('/panel/exportar-excel')
            ->assertOk()
            ->getContent();

        $tmpBal = tempnam(sys_get_temp_dir(), 'lat_bal_');
        $this->assertNotFalse($tmpBal);
        file_put_contents($tmpBal, $balanceBytes);
        $zipBal = new ZipArchive;
        $this->assertTrue($zipBal->open($tmpBal) === true);

        try {
            $sheet3 = html_entity_decode((string) $zipBal->getFromName('xl/worksheets/sheet3.xml'), ENT_XML1 | ENT_QUOTES, 'UTF-8');
            $sheet4 = html_entity_decode((string) $zipBal->getFromName('xl/worksheets/sheet4.xml'), ENT_XML1 | ENT_QUOTES, 'UTF-8');

            $this->assertStringNotContainsString(__('lat.mov_quincena'), $sheet3);
            $this->assertStringContainsString('<c r="E7" s="15"><f>SUMIF(B5:B6,"Venta de producto lácteo",E5:E6)</f><v>0</v></c>', $sheet3);
            $this->assertStringContainsString('<c r="F7" s="11"><f>SUMIF(B5:B6,"Venta de producto lácteo",F5:F6)</f><v>150</v></c>', $sheet3);
            $this->assertStringContainsString('<c r="E8" s="15"><f>SUMIF(B5:B6,"<>Venta de producto lácteo",E5:E6)</f><v>0</v></c>', $sheet3);
            $this->assertStringContainsString('<c r="F8" s="11"><f>SUMIF(B5:B6,"<>Venta de producto lácteo",F5:F6)</f><v>35</v></c>', $sheet3);
            $this->assertStringContainsString('<c r="F9" s="11"><f>F7-F8</f><v>115</v></c>', $sheet3);
            $this->assertStringContainsString('s="15"><f>SUM(G5:G', $sheet4);
            $this->assertStringContainsString('s="15"><f>SUM(I5:I', $sheet4);
        } finally {
            $zipBal->close();
            @unlink($tmpBal);
        }
    }

    public function test_finanzas_grid_js_no_llama_sync_total_al_iniciar_y_preserva_strong_en_neto(): void
    {
        $admin = User::where('usuario', 'rodrigo')->firstOrFail();

        $panel = $this->actingAs($admin)->get('/panel');

        $panel->assertOk();
        $panel->assertSee('<td class="num num-tabular" id="liq-sum-neto"><strong>', false);

        $js = file_get_contents(public_path('js/lat-finanzas-grid.js'));
        $this->assertIsString($js);

        $this->assertSame(1, preg_match('/function initConceptoTarifaCalc\(opts\)\s*\{(.*?)\n  \}/s', $js, $initCalcMatch));
        $this->assertSame(2, substr_count($initCalcMatch[1], 'addEventListener(\'input\', syncTotal)'));
        $this->assertSame(2, substr_count($initCalcMatch[1], 'addEventListener(\'change\', syncTotal)'));
        $this->assertDoesNotMatchRegularExpression('/^\s*syncTotal\s*\(\s*\)\s*;/m', $initCalcMatch[1]);

        $this->assertSame(1, preg_match('/document\.addEventListener\(\'DOMContentLoaded\',\s*\(\)\s*=>\s*\{(.*?)\n  \}\);/s', $js, $domReadyMatch));
        $this->assertStringNotContainsString('syncTotal(', $domReadyMatch[1]);

        $this->assertStringContainsString("const netoStrong = sumNetoEl.querySelector('strong');", $js);
        $this->assertStringContainsString("const strongEl = document.createElement('strong');", $js);
        $this->assertStringNotContainsString('sumNetoEl.textContent = netoText', $js);
    }
}
