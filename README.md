# MiliBrows Studio — Backend API

API REST desarrollada en **Laravel 13**, **PHP 8.3+** y **MySQL 8+** para el portal web de clientes, el panel interno del estudio y la aplicación móvil de **MiliBrows Studio**.

> Proyecto académico (IDAT – EFSRT) basado en el negocio MiliBrows Studio.

## Ver la demo

El sistema completo está publicado y se puede usar sin instalar nada:

- **Portal de clientes:** https://reservas.milibrows.workers.dev
- **Panel interno del estudio:** https://panel.milibrows.workers.dev

Las cuentas para entrar a la demo se entregan por separado.

## Proyectos relacionados

El sistema tiene tres partes. Esta API es la base de las otras dos:

| Proyecto | Repositorio | Qué es |
| --- | --- | --- |
| **Backend API** (este) | [backend-api-milibrows](https://github.com/milerflores/backend-api-milibrows) | API Laravel + MySQL |
| Frontend web | [fronted-web-milibrows](https://github.com/milerflores/fronted-web-milibrows) | Portal de clientes y panel interno (React) |
| App móvil | [app-movil-milibrows](https://github.com/milerflores/app-movil-milibrows) | App de clientes (Expo / React Native) |

Para levantar el sistema en local, empieza por este proyecto. Luego sigue con el frontend y, si quieres, con la app móvil.

## Funcionalidades

- **Acceso:** registro de clientes con documento (`DNI`, `CE`, `PAS`) y **verificación de correo**, inicio de sesión web (cookies Sanctum + CSRF) y con token para la app móvil, recuperación de contraseña por enlace temporal y autenticación de dos factores (TOTP) para el personal.
- **Agenda:** disponibilidad real según horarios del estudio, jornadas, ausencias y cierres; reservas con uno o varios servicios; reprogramación, cancelación, cierre de atención por servicio y notas de tratamiento.
- **Cobros:** pagos totales o parciales (Efectivo, Yape, Plin, Tarjeta, Transferencia), anulaciones con motivo y descuentos manuales.
- **Fidelización:** puntos por pagos, niveles (**Glow**, **Golden**, **VIP**) con descuento automático y ajustes manuales.
- **Inventario:** insumos, movimientos de stock, entregas a estilistas y alertas de reposición.
- **Personal:** cuentas, roles (Administración, Recepción, Estilista), horarios, ausencias y servicios habilitados.
- **Avisos por correo:** confirmación, reprogramación, cancelación y recordatorio de citas.

## Requisitos

- **PHP** 8.3 o superior, con las extensiones `pdo_mysql`, `mbstring`, `openssl`, `fileinfo` y `gd`
- **Composer** 2.x
- **MySQL** 8.0 o superior
- **Node.js** 20+ (opcional, solo para regenerar el contrato OpenAPI)

## Instalación

1. **Clonar el repositorio e instalar las dependencias**

   ```bash
   git clone https://github.com/milerflores/backend-api-milibrows.git
   cd backend-api-milibrows
   composer install
   ```

2. **Crear el archivo de entorno**

   ```bash
   cp .env.example .env
   php artisan key:generate
   ```

   En Windows (PowerShell) puedes usar `copy .env.example .env` en lugar de `cp`.

   Ajusta en `.env` los datos de tu MySQL. El resto de valores ya viene listo para trabajar en local:

   ```dotenv
   DB_HOST=127.0.0.1
   DB_PORT=3306
   DB_DATABASE=milibrows
   DB_USERNAME=root
   DB_PASSWORD=
   ```

3. **Crear la base de datos y las tablas**

   Crea en MySQL una base vacía llamada `milibrows`:

   ```sql
   CREATE DATABASE milibrows CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   ```

   Luego ejecuta las migraciones:

   ```bash
   php artisan migrate
   php artisan storage:link
   ```

4. **Crear la cuenta de Administración**

   ```bash
   php artisan milibrows:crear-admin <correo> <dni> <nombre> <apellido_paterno> [apellido_materno]
   ```

   Ejemplo:

   ```bash
   php artisan milibrows:crear-admin admin@milibrows.test 12345678 Ana Torres Ruiz
   ```

   El comando pide la contraseña en la terminal: mínimo 10 caracteres, con mayúsculas, minúsculas y números.

5. **Cargar datos de prueba (recomendado)**

   ```bash
   php artisan db:seed --class=DatosPruebaSeeder
   ```

   Carga servicios, estilistas, horarios, clientes, citas, cobros, puntos e inventario. Necesita la cuenta de Administración del paso anterior y una base recién migrada. Si la base ya tiene datos, ejecuta `php artisan migrate:fresh`, vuelve a crear el administrador y repite este paso.

   El seeder crea cuentas de **recepción**, **estilistas** y **clientes**. Sus correos y contraseñas quedan en el archivo local `storage/app/private/datos-prueba.json`. Más detalles en [docs/DATOS_PRUEBA.md](docs/DATOS_PRUEBA.md).

## Levantar el servidor

```bash
php artisan serve
```

La API queda disponible en `http://localhost:8000/api/v1`. Con esto ya puedes levantar el frontend web.

Si vas a usar la app móvil en un **celular físico** (no en el emulador), levanta el servidor para toda la red local:

```bash
php artisan serve --host=0.0.0.0 --port=8000
```

### Recordatorios de citas (opcional)

Los recordatorios se envían un día antes de cada cita. Para que se procesen en local, deja corriendo en otra terminal:

```bash
php artisan schedule:work
```

Las confirmaciones, reprogramaciones y cancelaciones no necesitan este comando: se envían al momento.

## Cómo funciona en local

- **Los correos no se envían de verdad.** Con `MAIL_MAILER=log`, cada correo se escribe en `storage/logs/laravel.log`. Ahí encontrarás, por ejemplo, el enlace para **restablecer una contraseña** o para **verificar el correo** de un cliente nuevo: cópialo y ábrelo en el navegador.
- **Los clientes nuevos deben verificar su correo antes de reservar.** Al registrarse, el enlace de verificación queda en el log; ábrelo y la cuenta queda lista. Las cuentas que crea el seeder ya vienen verificadas.
- **La cuenta de Administración pide doble factor (MFA).** La primera vez que inicies sesión en el panel se mostrará un código QR. Escanéalo con una app como Google Authenticator o Microsoft Authenticator y escribe el código de 6 dígitos. Recepción y Estilistas pueden activarlo si quieren.
- **Las imágenes** de servicios y del personal se guardan en `storage/app/public`. No necesitan configuración adicional.

## Pruebas automatizadas

```bash
php artisan test
```

Las pruebas usan una base aparte llamada `milibrows_pruebas`, que se crea sola. Tus datos de `milibrows` no se modifican. MySQL debe estar encendido.

## Problemas frecuentes

| Problema | Causa probable | Solución |
| --- | --- | --- |
| `SQLSTATE[HY000] [2002] No connection could be made…` | MySQL está apagado o los datos de `.env` no coinciden | Inicia MySQL y revisa `DB_HOST`, `DB_PORT`, `DB_USERNAME` y `DB_PASSWORD` |
| `Unknown database 'milibrows'` | La base no existe | Créala (paso 3 de la instalación) |
| El seeder dice que primero crees la cuenta de Administración | Falta el administrador | Ejecuta `php artisan milibrows:crear-admin …` |
| El seeder dice que la base ya tiene servicios o citas | Los datos de prueba solo se cargan sobre una base vacía | `php artisan migrate:fresh`, crea el administrador y vuelve a ejecutar el seeder |
| `Failed to listen on 127.0.0.1:8000` | El puerto 8000 está ocupado | Cierra el otro proceso, o usa `php artisan serve --port=8001` y ajusta el frontend |
| No llega el correo de recuperación o de verificación | En local los correos no se envían | Busca el enlace en `storage/logs/laravel.log` |
| Un cliente no puede reservar | No verificó su correo | Abre el enlace de verificación que está en el log |

## Contrato de la API (OpenAPI)

La documentación de los endpoints (**78 rutas / 106 operaciones** bajo `/api/v1`) está en [docs/openapi.yaml](docs/openapi.yaml). Puedes abrirla en https://editor.swagger.io para verla de forma interactiva. Para regenerarla después de cambiar rutas o esquemas:

```bash
node scripts/generar-openapi.cjs
```

## Estructura del proyecto

```text
app/
├── Console/Commands/    # Comando milibrows:crear-admin
├── Http/Middleware/     # Acceso habilitado (MFA), roles requeridos y sesión web
├── Mail/                # Correos de avisos de citas
├── Models/              # Modelos de las tablas de negocio (en español)
├── Modules/
│   ├── Acceso/          # Registro, verificación de correo, login, contraseñas, MFA y tokens móviles
│   ├── Administracion/  # Servicios, categorías, configuración del estudio, horarios, cierres y avisos
│   ├── Agenda/          # Disponibilidad, reservas, reprogramación, atención, notas y descuentos
│   ├── Avisos/          # Envío de avisos de citas por correo
│   ├── Caja/            # Cobros, anulaciones, métodos de pago e ingresos
│   ├── Clientes/        # Fichas, perfil, historial, pagos y fidelización del cliente
│   ├── Fidelizacion/    # Niveles, puntos, ajustes y motivos de descuento
│   ├── Inventario/      # Insumos, movimientos, entregas y asignaciones
│   └── Personal/        # Empleados, cuentas, horarios, ausencias y servicios habilitados
├── Policies/            # Permisos sobre citas
└── Support/             # Utilidades (paginación, documentos, montos)
database/
├── migrations/          # Esquema, triggers, procedimientos y catálogos iniciales
├── modelo/              # Esquema físico exportado (SQL)
└── seeders/             # DatosPruebaSeeder
docs/                    # Alcance, diagramas entidad-relación, OpenAPI y Postman
resources/views/         # Plantillas de correos y página de verificación de correo
```
