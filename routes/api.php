<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

use App\Models\Usuario;
use App\Models\ApiToken;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Support\Carbon;
/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/
Route::get('/me', function (Request $request) {
    $user = $request->attributes->get('auth_user');

    return response()->json([
        'ok' => true,
        'user' => $user->makeHidden(['contrasena']),
    ]);
})->middleware('api.token');
//login y generacion de token
Route::post('/login', function () {
    $email = request('email');
    $password = request('password');

    if (!$email || !$password) {
        return response()->json([
            'ok' => false,
            'message' => 'Faltan credenciales'
        ], 422);
    }

    $user = Usuario::query()
        ->where('email', $email)
        ->where('activo', 1)
        ->first();

    if (!$user || !Hash::check($password, $user->contrasena)) {
        return response()->json([
            'ok' => false,
            'message' => 'Credenciales inválidas'
        ], 401);
    }

    // token en claro (solo se devuelve una vez)
    $plainToken = Str::random(40);
    $tokenHash = hash('sha256', $plainToken);

    // opcional: expirar en 30 días
    $expiresAt = Carbon::now()->addDays(30);

    ApiToken::create([
        'usuario_id' => $user->id,
        'token_hash' => $tokenHash,
        'expires_at' => $expiresAt,
        'created_at' => Carbon::now(),
    ]);

    return response()->json([
        'ok' => true,
        'token' => $plainToken,
        'expires_at' => $expiresAt->toISOString(),
        'user' => $user->makeHidden(['contrasena']),
    ]);
});
//logout y eliminacion de token
Route::post('/logout', function (Request $request) {

    $header = $request->header('Authorization');
    $plainToken = trim(str_replace('Bearer', '', $header));
    $tokenHash = hash('sha256', $plainToken);

    ApiToken::query()->where('token_hash', $tokenHash)->delete();

    return response()->json(['ok' => true]);
})->middleware('api.token');

Route::get('/usuarios/first', function () {
    $u = Usuario::query()->first();

    if (!$u) {
        return response()->json(['ok' => false, 'message' => 'No hay usuarios en la tabla'], 404);
    }

    // Por seguridad, no regresamos contrasena
    return response()->json([
        'ok' => true,
        'data' => $u->makeHidden(['contrasena']),
    ]);
});

Route::get('/clientes', function () {
    $page = max(1, (int) request('page', 1));
    $perPage = (int) request('per_page', 20);
    $perPage = max(1, min(100, $perPage));
    $q = trim((string) request('q', ''));

    // 1) Conteo de caballos por cliente
    $caballosCountSub = DB::table('Caballos')
        ->select('ClienteID', DB::raw('COUNT(*) as caballos_count'))
        ->groupBy('ClienteID');

    // 2) Total cargos por cliente = SUM(sr.cantidad * sr.Costo) via Caballos
    $cargosSub = DB::table('Caballos as cb')
        ->join('serviciosrealizados as sr', 'sr.CaballoID', '=', 'cb.CaballoID')
        ->select('cb.ClienteID', DB::raw('COALESCE(SUM(sr.cantidad * sr.Costo), 0) as total_cargos'))
        ->groupBy('cb.ClienteID');

    // 3) Total pagos por cliente = SUM(pagos.cantidad)
    $pagosSub = DB::table('pagos')
        ->select('ClienteID', DB::raw('COALESCE(SUM(cantidad), 0) as total_pagos'))
        ->groupBy('ClienteID');

    $query = DB::table('Clientes as c')
        ->leftJoinSub($caballosCountSub, 'cc', fn($join) => $join->on('cc.ClienteID', '=', 'c.ClienteID'))
        ->leftJoinSub($cargosSub, 'cg', fn($join) => $join->on('cg.ClienteID', '=', 'c.ClienteID'))
        ->leftJoinSub($pagosSub, 'pg', fn($join) => $join->on('pg.ClienteID', '=', 'c.ClienteID'))
        ->select([
            'c.ClienteID',
            'c.Nombre',
            'c.AP',
            'c.AM',
            'c.Correo',
            'c.Telefono',
            'c.created_at',
            'c.estatus',

            DB::raw('COALESCE(cc.caballos_count, 0) as caballos_count'),
            DB::raw('COALESCE(cg.total_cargos, 0) as total_cargos'),
            DB::raw('COALESCE(pg.total_pagos, 0) as total_pagos'),
            DB::raw('(COALESCE(cg.total_cargos, 0) - COALESCE(pg.total_pagos, 0)) as saldo'),
        ]);

    if ($q !== '') {
        $query->where(function ($sub) use ($q) {
            $sub->where('c.Nombre', 'like', "%{$q}%")
                ->orWhere('c.Correo', 'like', "%{$q}%")
                ->orWhere('c.Telefono', 'like', "%{$q}%");
        });
    }

    $total = (clone $query)->distinct('c.ClienteID')->count('c.ClienteID');

    $rows = $query
        ->orderBy('c.ClienteID', 'desc')
        ->offset(($page - 1) * $perPage)
        ->limit($perPage)
        ->get();

    return response()->json([
        'ok' => true,
        'meta' => [
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'total_pages' => (int) ceil($total / $perPage),
            'q' => $q,
        ],
        'count' => $rows->count(),
        'data' => $rows,
    ]);
})->middleware('api.token');




// Detalle de cliente por ID
Route::get('/clientes/{id}', function ($id) {

    $cliente = DB::table('Clientes')
        ->where('ClienteID', $id)
        ->first();

    if (!$cliente) {
        return response()->json([
            'ok' => false,
            'message' => 'Cliente no encontrado'
        ], 404);
    }

    return response()->json([
        'ok' => true,
        'data' => $cliente
    ]);

})->middleware('api.token');

// Listado de caballos de un cliente
Route::get('/clientes/{id}/caballos', function ($id) {

    // Validar que el cliente exista
    $clienteExiste = DB::table('Clientes')
        ->where('ClienteID', $id)
        ->exists();

    if (!$clienteExiste) {
        return response()->json([
            'ok' => false,
            'message' => 'Cliente no encontrado'
        ], 404);
    }

    // Traer caballos del cliente
    $caballos = DB::table('Caballos')
        ->where('ClienteID', $id)
        ->orderBy('CaballoID', 'desc')
        ->get();

    return response()->json([
        'ok' => true,
        'count' => $caballos->count(),
        'data' => $caballos,
    ]);

})->middleware('api.token');

//listado de caballos por id
Route::get('/caballos/{id}', function ($id) {

    $caballo = DB::table('Caballos')
        ->where('CaballoID', $id)
        ->first();

    if (!$caballo) {
        return response()->json([
            'ok' => false,
            'message' => 'Caballo no encontrado'
        ], 404);
    }

    return response()->json([
        'ok' => true,
        'data' => $caballo
    ]);

})->middleware('api.token');

//servicios de un caballo por id

Route::get('/caballos/{id}/servicios', function ($id) {

    // Validar que el caballo exista
    $caballoExiste = DB::table('Caballos')
        ->where('CaballoID', $id)
        ->exists();

    if (!$caballoExiste) {
        return response()->json([
            'ok' => false,
            'message' => 'Caballo no encontrado'
        ], 404);
    }

    // Traer servicios del caballo
    // IMPORTANTE: ajusta nombres de tabla/campos si en tu DB se llaman diferente
   $servicios = DB::table('serviciosrealizados as sr')
    ->join('Servicios as s', 's.ServID', '=', 'sr.ServicioID')
    ->where('sr.CaballoID', $id)
    ->orderBy('sr.id', 'desc')
    ->select([
    // serviciosrealizados
    'sr.id as realizado_id',
    'sr.CaballoID as caballo_id',
    'sr.ServicioID as servicio_id',
    'sr.cantidad as cantidad',
    'sr.Costo as costo',
    'sr.FechaServicio as fecha_servicio',
    'sr.notas as notas',
    'sr.FechaRegistro as fecha_registro',

    // Servicios (catálogo)
    's.ServID as catalogo_id',
    's.ScType as servicio_nombre',
    // 's.Descripcion as servicio_descripcion',
    ])
    ->get();

    return response()->json([
        'ok' => true,
        'count' => $servicios->count(),
        'data' => $servicios,
    ]);

})->middleware('api.token');

//ccambiar de estatus un caballo
Route::patch('/caballos/{id}/estatus', function (Request $request, $id) {
    $id = (int) $id;
    $estatus = (int) $request->input('estatus', 0);

    // Validar estatus permitido
    if (!in_array($estatus, [1, 2], true)) {
        return response()->json([
            'ok' => false,
            'message' => 'Estatus inválido. Usa 1 (Activo) o 2 (Inactivo).'
        ], 422);
    }

    // Verificar que exista el caballo
    $existe = DB::table('Caballos')->where('CaballoID', $id)->exists();
    if (!$existe) {
        return response()->json([
            'ok' => false,
            'message' => 'Caballo no encontrado'
        ], 404);
    }

    DB::table('Caballos')
        ->where('CaballoID', $id)
        ->update([
            'estatus' => $estatus,
        ]);

    // Devolver el registro actualizado
    $caballo = DB::table('Caballos')
        ->where('CaballoID', $id)
        ->first();

    return response()->json([
        'ok' => true,
        'message' => 'Estatus actualizado',
        'data' => $caballo,
    ]);

})->middleware('api.token');


//crear un caballo nuevo
Route::post('/caballos', function (Request $request) {

    $data = $request->validate([
        'ClienteID'   => ['required','integer','min:1'],

        'Nombre'      => ['nullable','string','max:250'],
        'FNacimiento' => ['nullable','date'],

        'Color'       => ['nullable','string','max:250'],
        'Sexo'        => ['nullable','string','max:250'],
        'Raza'        => ['nullable','string','max:250'],

        'ClubID'      => ['nullable','integer','min:1'],
        'Microchip'   => ['nullable','numeric'],

        // archivo (no string)
        'fotoChip'    => ['nullable','file','mimes:jpg,jpeg,png,webp','max:5120'], // 5MB

        'estatus'     => ['nullable','in:1,2'],
        'fechaRegistro' => ['nullable','date'],
    ]);

    // 1) Subir archivo si viene
    $fotoUrl = null;

    if ($request->hasFile('fotoChip')) {
        $file = $request->file('fotoChip');

        // nombre legacy-friendly, único
        $filename = 'chip_' . now()->format('Ymd_His') . '_' . Str::random(8) . '.' . $file->getClientOriginalExtension();

        // guarda en: storage/app/public/caballos/chips/...
        $path = $file->storeAs('caballos/chips', $filename, 'public');

        // URL pública (asegúrate de tener storage:link)
        $fotoUrl = asset('storage/' . $path);

        // seguridad extra por si excede 255 (muy raro con asset(), pero por si tu dominio es largo)
        if (strlen($fotoUrl) > 255) {
            // fallback: guarda solo el path relativo
            $fotoUrl = 'storage/' . $path;
        }
    }

    // 2) Insert
    $insert = [
        'ClienteID'     => (int) $data['ClienteID'],
        'Nombre'        => $data['Nombre'] ?? null,
        'FNacimiento'   => $data['FNacimiento'] ?? null,

        'Color'         => $data['Color'] ?? null,
        'Sexo'          => $data['Sexo'] ?? null,
        'Raza'          => $data['Raza'] ?? null,

        'ClubID'        => isset($data['ClubID']) ? (int)$data['ClubID'] : null,
        'Microchip'     => $data['Microchip'] ?? null,

        'fotoChip'      => $fotoUrl, // URL legacy
        'estatus'       => isset($data['estatus']) ? (int)$data['estatus'] : 1,
        'fechaRegistro' => $data['fechaRegistro'] ?? now()->toDateString(),
    ];

    \Log::info('[CABALLOS] insert', $insert);

    $caballoId = DB::table('caballos')->insertGetId($insert);

    $caballo = DB::table('caballos')->where('CaballoID', $caballoId)->first();

    return response()->json([
        'ok' => true,
        'message' => 'Caballo creado',
        'data' => $caballo
    ], 201);

})->middleware('api.token');
//servicios catalogo general
Route::get('/servicios', function () {

    $rows = DB::table('Servicios')
        ->orderBy('ServID', 'asc')
        ->get();

    return response()->json([
        'ok' => true,
        'count' => $rows->count(),
        'data' => $rows,
    ]);

})->middleware('api.token');

//desactivar servicios


//buscadorde servicios
// Buscar servicios por nombre (campo ScType)
Route::get('/servicios/buscar', function (Illuminate\Http\Request $request) {
    $query = $request->input('q'); // parámetro de búsqueda

    $rows = DB::table('Servicios')
        ->where('ScType', 'like', "%{$query}%") // búsqueda parcial
        ->orderBy('ServID', 'asc')
        ->get();

    return response()->json([
        'ok' => true,
        'count' => $rows->count(),
        'data' => $rows,
    ]);
})->middleware('api.token');

//Actiovar desactivar servicios
Route::patch('/servicios/{id}/estatus', function (Request $request, $id) {

    $id = (int) $id;
    $estatus = (int) $request->input('estatus', 0);

    // Validar estatus
    if (!in_array($estatus, [1, 2], true)) {
        return response()->json([
            'ok' => false,
            'message' => 'Estatus inválido. Usa 1 (Activo) o 2 (Inactivo).'
        ], 422);
    }

    // Verificar que exista el servicio
    $existe = DB::table('Servicios')
        ->where('ServID', $id)
        ->exists();

    if (!$existe) {
        return response()->json([
            'ok' => false,
            'message' => 'Servicio no encontrado'
        ], 404);
    }

    // Actualizar estatus
    DB::table('Servicios')
        ->where('ServID', $id)
        ->update([
            'estatus' => $estatus
        ]);

    // Devolver servicio actualizado
    $servicio = DB::table('Servicios')
        ->where('ServID', $id)
        ->first();

    return response()->json([
        'ok' => true,
        'message' => 'Estatus actualizado',
        'data' => $servicio
    ]);

})->middleware('api.token');
//Editar Servicio
Route::patch('/servicios/{id}', function (Request $request, $id) {

    $id = (int) $id;

    // Validación mínima (legacy friendly)
    $data = $request->validate([
        'ScType'  => ['required', 'string', 'max:255'],
        'Precio'  => ['required', 'numeric', 'min:0'],
    ]);

    // Verificar que exista
    $existe = DB::table('Servicios')
        ->where('ServID', $id)
        ->exists();

    if (!$existe) {
        return response()->json([
            'ok' => false,
            'message' => 'Servicio no encontrado'
        ], 404);
    }

    // Actualizar
    DB::table('Servicios')
        ->where('ServID', $id)
        ->update([
            'ScType'  => $data['ScType'],
            'Precio'  => $data['Precio'],
        ]);

    // Regresar actualizado
    $servicio = DB::table('Servicios')
        ->where('ServID', $id)
        ->first();

    return response()->json([
        'ok' => true,
        'message' => 'Servicio actualizado',
        'data' => $servicio
    ]);

})->middleware('api.token');
//termina Editar Servicio
//metrias de servicios
Route::get('/servicios/{id}/detalle', function (Request $request, $id) {
    $id = (int) $id;

    // 1) Servicio base
    $servicio = DB::table('Servicios')->where('ServID', $id)->first();
    if (!$servicio) {
        return response()->json(['ok' => false, 'message' => 'Servicio no encontrado'], 404);
    }

    // 2) Año/mes seleccionables
    $currentYear = (int) date('Y');
    $currentMonth = (int) date('m');

    $year  = (int) $request->query('year', $currentYear);
    $month = $request->has('month') ? (int) $request->query('month') : $currentMonth;

    // Validaciones
    if ($year < 2000 || $year > ($currentYear + 1)) {
        return response()->json(['ok' => false, 'message' => 'year inválido'], 422);
    }
    if ($month < 1 || $month > 12) {
        return response()->json(['ok' => false, 'message' => 'month inválido'], 422);
    }

    // 3) Métricas
    $usosAnio = DB::table('serviciosrealizados')
        ->where('ServicioID', $id)
        ->whereYear('FechaServicio', $year)
        ->count();

    $usosMes = DB::table('serviciosrealizados')
        ->where('ServicioID', $id)
        ->whereYear('FechaServicio', $year)
        ->whereMonth('FechaServicio', $month)
        ->count();

    // Última vez usado (global, no depende de year)
    $ultimaFecha = DB::table('serviciosrealizados')
        ->where('ServicioID', $id)
        ->max('FechaServicio');

    // Caballo top (por el año seleccionado)
    $caballoTop = DB::table('serviciosrealizados as sr')
        ->join('Caballos as c', 'c.CaballoID', '=', 'sr.CaballoID')
        ->where('sr.ServicioID', $id)
        ->whereYear('sr.FechaServicio', $year)
        ->groupBy('sr.CaballoID', 'c.Nombre')
        ->orderByRaw('COUNT(*) DESC')
        ->select([
            'sr.CaballoID as caballo_id',
            'c.Nombre as caballo_nombre',
            DB::raw('COUNT(*) as usos'),
        ])
        ->first();

    return response()->json([
        'ok' => true,
        'meta' => [
            'year' => $year,
            'month' => $month,
        ],
        'data' => [
            'servicio' => $servicio,
            'stats' => [
                'usos_anio_actual' => $usosAnio,   // (ahora es "usos del año seleccionado")
                'usos_mes_actual' => $usosMes,     // (mes seleccionado dentro del año)
                'ultima_vez_usado' => $ultimaFecha,
                'caballo_top' => $caballoTop ? [
                    'caballo_id' => (int) $caballoTop->caballo_id,
                    'caballo_nombre' => $caballoTop->caballo_nombre,
                    'usos' => (int) $caballoTop->usos,
                ] : null,
            ],
        ],
    ]);

})->middleware('api.token');
//lista de caballos

//lista de clubes
Route::get('/clubes', function(){
    $clubes = DB::table('clubs')
        ->select([
            'clubs.*',
            DB::raw('(SELECT COUNT(*) FROM caballos WHERE caballos.ClubID = clubs.ClubID) as cantidad_caballos')
        ])
        ->orderBy('ClubID')
        ->get();

    return response()->json([
        'ok' => true,
        'count' => $clubes->count(),
        'data' => $clubes,
    ]);
})->middleware('api.token');


Route::get('/caballos', function () {
    $page = max(1, (int) request('page', 1));
    $perPage = (int) request('per_page', 50);
    $perPage = max(1, min(100, $perPage));

    $q = trim((string) request('q', ''));

    $query = DB::table('Caballos as c')
        ->leftJoin('clientes as cl', 'cl.ClienteID', '=', 'c.ClienteID')
        ->select([
            'c.*',
            'cl.ClienteID as cliente_id',
            'cl.Nombre as cliente_nombre',     // Ajusta si tu campo se llama distinto
            'cl.AP as cliente_apellido', // opcional, ajusta si existe
        ]);

    if ($q !== '') {
        $query->where(function ($sub) use ($q) {
            $sub->where('c.Nombre', 'like', "%{$q}%")
                ->orWhere('c.Color', 'like', "%{$q}%")
                ->orWhere('c.Raza', 'like', "%{$q}%")
                // opcional: permitir buscar por nombre del cliente
                ->orWhere('cl.Nombre', 'like', "%{$q}%")
                ->orWhere('cl.AP', 'like', "%{$q}%");
        });
    }

    // Importante: cuando hay joins, para el total conviene contar por PK única
    $total = (clone $query)->distinct('c.CaballoID')->count('c.CaballoID');

    $rows = $query
        ->orderBy('c.CaballoID', 'desc')
        ->offset(($page - 1) * $perPage)
        ->limit($perPage)
        ->get();

    return response()->json([
        'ok' => true,
        'meta' => [
            'page' => $page,
            'per_page' => $perPage,
            'total' => $total,
            'total_pages' => (int) ceil($total / $perPage),
            'q' => $q,
        ],
        'count' => $rows->count(),
        'data' => $rows,
    ]);
})->middleware('api.token');

//Editar caballos

Route::patch('/caballos/{id}/editar', function (Request $request, $id) {

    // 1️⃣ Verificar existencia
    $caballo = DB::table('Caballos')->where('CaballoID', $id)->first();

    if (!$caballo) {
        return response()->json([
            'ok' => false,
            'message' => 'Caballo no encontrado'
        ], 404);
    }

    // 2️⃣ Validación (campos editables)
    $data = $request->validate([
    'ClienteID'     => 'sometimes|integer',
    'Nombre'        => 'sometimes|string|max:100',
    'Fnacimiento'   => 'sometimes|date',
    'Color'         => 'sometimes|string|max:50',
    'Sexo'          => 'sometimes|in:M,H',
    'Raza'          => 'sometimes|string|max:100',
    'ClubID'        => 'sometimes|integer',
    'Microchip'     => 'sometimes|integer',
    'estatus'       => 'sometimes|integer',
    'fotoChip'      => 'sometimes|string|max:150|nullable',
    'fechaRegistro' => 'sometimes|date'
    ]);

    // 3️⃣ Validar que venga al menos un campo
    if (empty($data)) {
        return response()->json([
            'ok' => false,
            'message' => 'No se enviaron datos para actualizar'
        ], 422);
    }

    // 4️⃣ Actualizar
    DB::table('Caballos')
        ->where('CaballoID', $id)
        ->update(array_merge(
            $data,
            ['updated_at' => now()]
        ));

    // 5️⃣ Respuesta final
    return response()->json([
        'ok' => true,
        'message' => 'Caballo actualizado correctamente',
        'caballo_id' => $id
    ]);
})->middleware('api.token');

//servicio por id
Route::get('/servicios/{id}', function ($id) {

    $servicio = DB::table('Servicios')
        ->where('ServID', $id)
        ->first();

    if (!$servicio) {
        return response()->json([
            'ok' => false,
            'message' => 'Servicio no encontrado'
        ], 404);
    }

    return response()->json([
        'ok' => true,
        'data' => $servicio
    ]);

    })->middleware('api.token');

Route::get('/usuarios/activos', function () {
    $rows = Usuario::query()
        ->where('activo', 1)
        ->orderBy('id')
        ->get()
        ->makeHidden(['contrasena']);

    return response()->json(['ok' => true, 'count' => $rows->count(), 'data' => $rows]);
    });

Route::middleware('auth:sanctum')->get('/user', function (Request $request) {
    return $request->user();
    });


//insertar servicios 
Route::post('/caballos/{id}/servicios', function (Request $request, $id) {

    // 1) Validar que el caballo exista
    $caballoExiste = DB::table('Caballos')->where('CaballoID', $id)->exists();
    if (!$caballoExiste) {
        return response()->json(['ok' => false, 'message' => 'Caballo no encontrado'], 404);
    }

    // 2) Validación mínima de payload
    $servicioId = (int) $request->input('servicio_id');
    $cantidad   = $request->input('cantidad', 1);
    $costo      = $request->input('costo');
    $fecha      = $request->input('fecha_servicio'); // opcional
    $notas      = $request->input('notas');          // opcional

    if (!$servicioId) {
        return response()->json(['ok' => false, 'message' => 'Falta servicio_id'], 422);
    }

    // 3) Validar que el servicio exista en catálogo
    $servicioExiste = DB::table('Servicios')->where('ServID', $servicioId)->exists();
    if (!$servicioExiste) {
        return response()->json(['ok' => false, 'message' => 'Servicio no encontrado'], 404);
    }

    if (!is_numeric($cantidad) || (float)$cantidad <= 0) {
        return response()->json(['ok' => false, 'message' => 'cantidad inválida'], 422);
    }

    if ($costo !== null && !is_numeric($costo)) {
        return response()->json(['ok' => false, 'message' => 'costo inválido'], 422);
    }

    // 4) Insert en tabla legacy serviciosrealizados
    $insertId = DB::table('serviciosrealizados')->insertGetId([
        'CaballoID'      => (int) $id,
        'ServicioID'     => (int) $servicioId,
        'cantidad'       => (float) $cantidad,
        'Costo'          => $costo === null ? null : (float) $costo,
        'FechaServicio'  => $fecha ?: date('Y-m-d'),
        'notas'          => $notas ?: null,
        'FechaRegistro'  => date('Y-m-d H:i:s'),
    ]);

    $creado = DB::table('serviciosrealizados as sr')
    ->join('Servicios as s', 's.ServID', '=', 'sr.ServicioID')
    ->where('sr.id', $insertId)
    ->select([
        'sr.id as realizado_id',
        'sr.CaballoID as caballo_id',
        'sr.ServicioID as servicio_id',
        'sr.cantidad as cantidad',
        'sr.Costo as costo',
        'sr.FechaServicio as fecha_servicio',
        'sr.notas as notas',
        'sr.FechaRegistro as fecha_registro',

        's.ServID as catalogo_id',
        's.ScType as Nombre_servicio',
        // 's.Descripcion as servicio_descripcion',
    ])
    ->first();

    return response()->json([
    'ok' => true,
    'data' => $creado,
], 201);


})->middleware('api.token');


//regiistro masivoo de servicios
Route::post('/serviciosrealizados/batch', function (Request $request) {

    $caballoIds = $request->input('caballo_ids', []);
    $fecha      = $request->input('fecha_servicio'); // requerido
    $servicios  = $request->input('servicios', []);  // array requerido

    // Validaciones mínimas
    if (!is_array($caballoIds) || count($caballoIds) === 0) {
        return response()->json(['ok' => false, 'message' => 'Falta caballo_ids (array)'], 422);
    }
    if (!$fecha) {
        return response()->json(['ok' => false, 'message' => 'Falta fecha_servicio (YYYY-MM-DD)'], 422);
    }
    if (!is_array($servicios) || count($servicios) === 0) {
        return response()->json(['ok' => false, 'message' => 'Falta servicios (array)'], 422);
    }

    // Normalizar IDs únicos
    $caballoIds = array_values(array_unique(array_map('intval', $caballoIds)));

    // Validar que existan los caballos
    $caballosExistentes = DB::table('Caballos')
        ->whereIn('CaballoID', $caballoIds)
        ->pluck('CaballoID')
        ->all();

    $faltantesCaballos = array_values(array_diff($caballoIds, $caballosExistentes));
    if (count($faltantesCaballos) > 0) {
        return response()->json([
            'ok' => false,
            'message' => 'Caballos no encontrados',
            'faltantes' => $faltantesCaballos,
        ], 404);
    }

    // Validar que existan los servicios del catálogo y armar filas
    $rows = [];
    $now = date('Y-m-d H:i:s');

    foreach ($servicios as $item) {
        // $servicioId = isset($item['ServID']) ? (int) $item['ServID'] : 0;
        
        $servicioId = (int) ($item['servicio_id'] ?? $item['ServicioID'] ?? $item['ServID'] ?? $item['id'] ?? 0);

        $cantidad   = isset($item['cantidad']) ? (float) $item['cantidad'] : 1;
        $costo      = $item['costo'] ?? null;
        $notas      = $item['notas'] ?? null;

        if (!$servicioId) {
            return response()->json(['ok' => false, 'message' => 'Cada item de servicios requiere servicio_id'], 422);
        }
        if ($cantidad <= 0) {
            return response()->json(['ok' => false, 'message' => 'cantidad inválida'], 422);
        }
        if ($costo !== null && !is_numeric($costo)) {
            return response()->json(['ok' => false, 'message' => 'costo inválido'], 422);
        }

        $existe = DB::table('Servicios')->where('ServID', $servicioId)->exists();
        if (!$existe) {
            return response()->json(['ok' => false, 'message' => "Servicio no encontrado: $servicioId"], 404);
        }

        foreach ($caballoIds as $caballoId) {
            $rows[] = [
                'CaballoID'     => $caballoId,
                'ServicioID'    => $servicioId,
                'cantidad'      => $cantidad,
                'Costo'         => $costo === null ? null : (float) $costo,
                'FechaServicio' => $fecha,
                'notas'         => $notas ?: null,
                'FechaRegistro' => $now,
            ];
        }
    }
    $lastIdBefore = (int) DB::table('serviciosrealizados')->max('id');


    // Insert masivo en transacción
    DB::transaction(function () use ($rows) {
        DB::table('serviciosrealizados')->insert($rows);
    });

    // Traer solo los registros nuevos (id > lastIdBefore) con JOIN al catálogo
    $creados = DB::table('serviciosrealizados as sr')
    ->join('Servicios as s', 's.ServID', '=', 'sr.ServicioID')
    ->where('sr.id', '>', $lastIdBefore)
    ->whereIn('sr.CaballoID', $caballoIds)
    ->where('sr.FechaServicio', $fecha)
    ->orderBy('sr.id', 'asc')
    ->select([
        'sr.id as realizado_id',
        'sr.CaballoID as caballo_id',
        'sr.ServicioID as servicio_id',
        'sr.cantidad as cantidad',
        'sr.Costo as costo',
        'sr.FechaServicio as fecha_servicio',
        'sr.notas as notas',
        'sr.FechaRegistro as fecha_registro',
        's.ServID as catalogo_id',
        's.ScType as servicio_nombre',
        // 's.Descripcion as servicio_descripcion',
    ])
    ->get();

    return response()->json([
    'ok' => true,
    'inserted' => count($rows),
    'data' => $creados,
    ], 201);


})->middleware('api.token');

//buscar un usuario por email
Route::get('/usuarios/by-email', function () {
    $email = request('email');

    if (!$email) {
        return response()->json(['ok' => false, 'message' => 'Falta parámetro email'], 422);
    }

    $u = Usuario::query()
        ->where('email', $email)
        ->where('activo', 1)
        ->first();

    if (!$u) {
        return response()->json(['ok' => false, 'message' => 'No encontrado o inactivo'], 404);
    }

    return response()->json([
        'ok' => true,
        'data' => $u->makeHidden(['contrasena']),
    ]);
});
//reistrar un pago a un cliente
Route::post('/pagos', function (Request $request) {

    $v = Validator::make($request->all(), [
        'ClienteID' => ['required', 'integer', 'min:1'],
        'cantidad'  => ['required', 'numeric', 'gt:0'],
        'notas'     => ['nullable', 'string', 'max:5000'],
        // opcional: permitir que manden fecha_registro si lo necesitas
        // 'fecha_registro' => ['nullable', 'date'],
    ], [
        'ClienteID.required' => 'ClienteID es requerido.',
        'cantidad.required'  => 'cantidad es requerida.',
        'cantidad.gt'        => 'cantidad debe ser mayor a 0.',
    ]);

    if ($v->fails()) {
        return response()->json([
            'ok' => false,
            'message' => 'Validación fallida.',
            'errors' => $v->errors(),
        ], 422);
    }

    $clienteId = (int) $request->input('ClienteID');
    $cantidad  = (float) $request->input('cantidad');
    $notas     = $request->input('notas');

    // Si quieres validar existencia del cliente en legacy, descomenta y ajusta tabla/campo:
    /*
    $exists = DB::table('Clientes')->where('ClienteID', $clienteId)->exists();
    if (!$exists) {
        return response()->json([
            'ok' => false,
            'message' => 'Cliente no existe.',
        ], 404);
    }
    */

    try {
        $now = Carbon::now()->format('Y-m-d H:i:s');

        $id = DB::table('pagos')->insertGetId([
            'ClienteID'      => $clienteId,
            'cantidad'       => $cantidad,
            'notas'          => $notas,
            'fecha_registro' => $now,
        ]);

        $row = DB::table('pagos')->where('id', $id)->first();

        return response()->json([
            'ok' => true,
            'message' => 'Pago registrado.',
            'data' => $row,
        ], 201);

    } catch (\Throwable $e) {
        return response()->json([
            'ok' => false,
            'message' => 'Error al registrar pago.',
            // en producción puedes ocultar esto
            'error' => $e->getMessage(),
        ], 500);
    }

})->middleware('api.token');


Route::get('/clientes/{clienteId}/pagos', function ($clienteId) {

    $clienteId = (int) $clienteId;

    $rows = DB::table('pagos')
        ->where('ClienteID', $clienteId)
        ->orderByDesc('fecha_registro')
        ->get();

    return response()->json([
        'ok' => true,
        'count' => $rows->count(),
        'data' => $rows,
    ]);

})->middleware('api.token');

//para obtener el saldo del cliente pagos - servicios
Route::get('/clientes/{clienteId}/cuenta', function ($clienteId) {

    $clienteId = (int) $clienteId;

    // 1) Total pagos + último pago
    $pagos = DB::table('pagos')
        ->where('ClienteID', $clienteId)
        ->selectRaw('COALESCE(SUM(cantidad), 0) as total_pagos')
        ->selectRaw('MAX(fecha_registro) as ultimo_pago')
        ->first();

    $totalPagos = (float) ($pagos->total_pagos ?? 0);
    $ultimoPago = $pagos->ultimo_pago ?? null;

    // 2) Total cargos por servicios realizados (sum(cantidad * Costo)) vía caballos del cliente
    $cargos = DB::table('serviciosrealizados as sr')
        ->join('Caballos as c', 'c.CaballoID', '=', 'sr.CaballoID')
        ->where('c.ClienteID', $clienteId)
        ->selectRaw('COALESCE(SUM(sr.cantidad * sr.Costo), 0) as total_cargos')
        ->first();

    $totalCargos = (float) ($cargos->total_cargos ?? 0);

    // 3) Saldo (deuda)
    $saldo = $totalCargos - $totalPagos;

    return response()->json([
        'ok' => true,
        'data' => [
            'ClienteID'     => $clienteId,
            'total_cargos'  => $totalCargos,
            'total_pagos'   => $totalPagos,
            'saldo'         => $saldo,
            'ultimo_pago'   => $ultimoPago,
        ],
    ]);

})->middleware('api.token');
//Cuentas del cliente por ID el resumen de cuentas que esta creado

Route::get('/clientes/{id}/cuentas', function ($id) {

    $cuenta = DB::table('cuentasclientes')
        ->where('ClienteID', $id)
        ->get();

    if (!$cuenta) {
        return response()->json([
            'ok' => false,
            'message' => 'No hay cuentas para este cliente'
        ], 404);
    }

    return response()->json([
        'ok' => true,
        'data' => $cuenta
    ]);

})->middleware('api.token');

//trae los datos del corte del cliente antes de crear la cuenta
Route::get('/clientes/{id}/cuentas/preview', function (Request $request, $id) {

    $clienteId   = (int) $id;
    $fechaInicio = $request->query('fechaInicio');
    $fechaFin    = $request->query('fechaFin');

    if ($clienteId <= 0 || !$fechaInicio || !$fechaFin) {
        return response()->json([
            'ok' => false,
            'message' => 'Parámetros inválidos. Requiere fechaInicio y fechaFin.'
        ], 422);
    }

    // Ajusta el nombre real de tu tabla de caballos si es "Caballos" o "caballos"
    // y los campos reales: CaballoID, ClienteID, Nombre...
    $rows = DB::table('serviciosrealizados as sr')
        ->join('caballos as ca', 'ca.CaballoID', '=', 'sr.CaballoID')
        ->where('ca.ClienteID', $clienteId)
        ->whereDate('sr.FechaServicio', '>=', $fechaInicio)
        ->whereDate('sr.FechaServicio', '<=', $fechaFin) // incluye ambas fechas
        ->groupBy('sr.CaballoID', 'ca.Nombre')
        ->selectRaw('
            sr.CaballoID,
            ca.Nombre as CaballoNombre,
            SUM(COALESCE(sr.cantidad, 1)) as serviciosCantidad,
            SUM(COALESCE(sr.cantidad, 1) * COALESCE(sr.Costo, 0)) as total
        ')
        ->orderBy('ca.Nombre')
        ->get();

    $totales = [
        'serviciosCantidad' => (int) $rows->sum('serviciosCantidad'),
        'total' => (float) $rows->sum('total'),
    ];

    return response()->json([
        'ok' => true,
        'data' => [
            'clienteId' => $clienteId,
            'fechaInicio' => $fechaInicio,
            'fechaFin' => $fechaFin,
            'rows' => $rows,
            'totales' => $totales,
        ]
    ]);

})->middleware('api.token');
//
//para crear una nueva cuenta para el cliente
Route::post('/clientes/{id}/cuentas', function (Request $request, $id) {

    $clienteId = (int) $id;

    $fechaInicio = $request->input('fechaInicio');
    $fechaFin    = $request->input('fechaFin');

    if ($clienteId <= 0 || !$fechaInicio || !$fechaFin) {
        return response()->json([
            'ok' => false,
            'message' => 'Parámetros inválidos. Requiere fechaInicio y fechaFin.'
        ], 422);
    }

    // Validación simple de rango
    if (strtotime($fechaInicio) === false || strtotime($fechaFin) === false) {
        return response()->json([
            'ok' => false,
            'message' => 'Formato de fecha inválido. Use YYYY-MM-DD.'
        ], 422);
    }

    if ($fechaInicio > $fechaFin) {
        return response()->json([
            'ok' => false,
            'message' => 'fechaInicio no puede ser mayor que fechaFin.'
        ], 422);
    }

    // Evitar duplicados del mismo corte
    $yaExiste = DB::table('cuentasclientes')
        ->where('ClienteID', $clienteId)
        ->where('fechaInicio', $fechaInicio)
        ->where('fechaFin', $fechaFin)
        ->exists();

    if ($yaExiste) {
        return response()->json([
            'ok' => false,
            'message' => 'Ya existe una cuenta para este cliente con ese rango de fechas.'
        ], 409);
    }

    // Re-calcular en servidor (no confiar en frontend)
    $totales = DB::table('serviciosrealizados as sr')
        ->join('caballos as ca', 'ca.CaballoID', '=', 'sr.CaballoID')
        ->where('ca.ClienteID', $clienteId)
        // ->whereDate('sr.FechaServicio', '>=', $fechaInicio)
        // ->whereDate('sr.FechaServicio', '<=', $fechaFin)
        ->where('sr.FechaServicio', '>=', $fechaInicio)
        ->where('sr.FechaServicio', '<=', $fechaFin)

        ->selectRaw('
            SUM(COALESCE(sr.cantidad, 1)) as serviciosCantidad,
            SUM(COALESCE(sr.cantidad, 1) * COALESCE(sr.Costo, 0)) as total
        ')
        ->first();

    $serviciosCantidad = (int) ($totales->serviciosCantidad ?? 0);
    $costoTotal        = (float) ($totales->total ?? 0);

    if ($serviciosCantidad <= 0) {
        return response()->json([
            'ok' => false,
            'message' => 'No hay servicios en ese rango. No se puede crear el corte.'
        ], 422);
    }

    $idCuenta = DB::table('cuentasclientes')->insertGetId([
        'ClienteID' => $clienteId,
        'Costo' => $costoTotal,                 // si tu columna es INT, considera redondeo
        'serviciosCantidad' => $serviciosCantidad,
        'fechaInicio' => $fechaInicio,
        'fechaFin' => $fechaFin,
        'fechaCreacion' => date('Y-m-d'),       // tu tabla dice DATE
    ]);

    $cuenta = DB::table('cuentasclientes')->where('id', $idCuenta)->first();

    return response()->json([
        'ok' => true,
        'data' => $cuenta
    ], 201);

})->middleware('api.token');
