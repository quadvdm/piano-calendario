# Reglas para Claude en este proyecto (animamusica.ar)

## Pruebas contra el sitio en vivo

**Incidente del 17/12/2026:** durante una revisión de seguridad, Claude hizo unas 26 consultas
seguidas desde el navegador integrado (que usa la conexión del usuario) a rutas sensibles
(`/.git`, `/config`, `/admin/backups`, etc.). El firewall del hosting lo tomó como un escaneo
malicioso y **bloqueó la IP de la casa del usuario**, que quedó sin acceso a su propio sitio
(referencia 6aa5edc8ecb7113ecba91c9feec3c7dc) y tuvo que contactar al soporte.

Reglas:

1. **Pedir permiso antes de probar el sitio en vivo.** Decir qué se va a consultar, cuántas
   consultas y desde qué conexión. Sin un "sí" explícito, no se hace.
2. **Nunca escanear desde la conexión del usuario.** El navegador integrado y Claude in Chrome
   salen por su IP: un bloqueo lo deja afuera a él.
3. **Despacio y poco:** como máximo 5 consultas por tanda y 1 cada 10 segundos.
4. **Frenar ante el primer 403 inesperado** (o una página de "Acceso bloqueado") y avisar.
   No reintentar.
5. **Revisar el código primero.** La copia del servidor por FTP alcanza para la mayoría de las
   preguntas de seguridad; probar en vivo es el último recurso.
6. **Para confirmar si un archivo está expuesto**, pedirle al usuario que abra esa URL él mismo,
   de a una.
7. **Nunca abrir direcciones que ejecutan acciones** (por ejemplo `login_mock.php`, o enlaces
   con `?confirm=yes`), ni siquiera para probarlas.

## Otras reglas del proyecto

- **El repositorio de GitHub es público.** Nunca commitear credenciales. Las de la base viven en
  `config/credenciales.php`, que está en `.gitignore` y existe solo en el servidor y en esta PC.
- **Antes de publicar por FTP**, comparar con el archivo del servidor: no pisar cambios hechos
  directamente en producción.
- **No commitear** `_servidor/`, los `.bat` ni los `*-log.txt`.
