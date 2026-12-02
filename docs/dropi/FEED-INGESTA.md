# Ingesta del Feed Diario — DropAnalytics → Lo Tengo (Dropi → KACHÉ)

> **Por qué existe:** el servidor no puede renovar el JWT del BFF de Dropi
> (el 2FA TOTP vive en el PC local). La vía robusta es el **modo FEED**:
> DropAnalytics (PC) genera el snapshot diario y lo **empuja** al servidor
> por este endpoint. `LTMS_Api_Dropi::get_feed()` lee el archivo resultante
> y el robot publica con los datos frescos.

---

## 1. El endpoint

```
POST /wp-json/ltms/v1/dropi/feed
Header: X-LTMS-Feed-Token: {token}
Body:   JSON del feed (tolera el envoltorio `const DASH_DATA = {…}` de data.js)
```

| Respuesta | Significado |
|---|---|
| `200 {ok:true, productos, proveedores, fecha_feed, path, feed_url_auto}` | Feed almacenado en `{uploads}/ltms-dropi/feed.json` |
| `403` | Token ausente/incorrecto (o **ningún token configurado** — falla cerrado) |
| `413` | Body > 10 MB |
| `422` | Body vacío o JSON inválido |
| `500` | No se pudo escribir el archivo en disco |

Implementación: `includes/business/class-ltms-business-dropi-feed-ingest.php`
(registrada por el Kernel en `boot_rest_api()`). Escritura atómica
(tmp + rename) y log `DROPI_FEED_INGESTED` con conteos.

## 2. Configuración (una sola vez)

1. **Genera un token** (en el PC):
   ```powershell
   -join ((48..57) + (97..122) | Get-Random -Count 40 | ForEach-Object { [char]$_ })
   ```
2. **Guárdalo en el servidor:** wp-admin → *LT Marketplace → Configuración →
   pestaña **"Dropi → KACHÉ"*** → campo **"Token de ingesta del feed"**.
   (Alternativa wp-config: `define( 'LTMS_DROPI_FEED_TOKEN', '…' );`)
3. **Autoconfiguración del feed:** al recibir la primera ingesta, si
   `ltms_dropi_feed_url` está vacía se llena sola con la ruta absoluta del
   archivo (`{uploads}/ltms-dropi/feed.json`). No sobrescribe decisiones previas.

## 3. Empuje diario desde el PC

Script listo: `bin/push-dropi-feed.ps1`.

```powershell
powershell -File bin\push-dropi-feed.ps1 `
    -Url "https://lo-tengo.com.co" `
    -Token "TU_TOKEN" `
    -Feed "C:\Users\User\IKI\dropi-analytics\dashboard\data.js"
```

Automatización diaria (Programador de tareas de Windows): ejecutar el push
**después** del snapshot de DropAnalytics (local-snapshot.js + analyze.ps1).

## 4. Seguridad

- Token comparado con `hash_equals` (anti timing-attack); puede guardarse
  cifrado (AES-256) desde la UI y se descifra al validar.
- Sin token configurado el endpoint **falla cerrado**: nadie puede inyectar
  un feed sin token.
- El JSON se re-serializa canónicamente antes de guardarse (sin BOM ni
  código extra); tamaño máximo 10 MB.
- El archivo vive en `uploads/ltms-dropi/` (sin ejecución PHP; el feed es
  datos, nunca código).

## 5. Verificación

```bash
# 1. Sin token → 403
curl -i -X POST https://lo-tengo.com.co/wp-json/ltms/v1/dropi/feed -d '{}'

# 2. Con token y un feed mínimo → 200
curl -i -X POST https://lo-tengo.com.co/wp-json/ltms/v1/dropi/feed \
  -H "X-LTMS-Feed-Token: TU_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"fecha":"2026-12-02","productos":[],"proveedores":[]}'
```

Tests unitarios de la lógica pura: `tests/unit/DropiFeedIngestTest.php`
(token, parseo DASH_DATA/BOM, persistencia atómica, autoconfiguración).
