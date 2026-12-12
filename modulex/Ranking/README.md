# Módulo Ranking y retos

Agrega al sistema de reservas:

- **Perfiles de jugador**: cada usuario decide si se une al ranking (al unirse elige su categoría inicial; nadie queda inscrito por defecto y la administración no puede inscribir a nadie, solo moverlo de categoría o sacarlo) (mano, nivel, disponibilidad, presentación y aviso por correo). Solo se muestra su nombre y nunca su correo. El celular solo se muestra si el jugador lo activa, y únicamente a su rival mientras tengan un reto activo (con botón de WhatsApp).
- **Ranking por categorías**: tabla por categoría con puntos, partidos jugados/ganados/perdidos, diferencia de sets y últimos resultados. Zonas de ascenso y descenso.
- **Temporadas**: al cerrar una temporada se guarda la tabla final, suben los mejores y bajan los últimos de cada categoría (configurable) y empieza una temporada nueva. Las temporadas anteriores se pueden consultar.
- **Retos entre jugadores**: un jugador reta a otro eligiendo cancha, día y un horario libre (se muestran solo los horarios libres). Al enviar el reto la cancha queda apartada con el sistema de reservas normal, a nombre de quien retó y con sus mismas reglas. Si el rival rechaza o no responde a tiempo (por defecto 3 horas antes del partido), se libera sola.
- **Doble confirmación**: uno registra el ganador y el marcador y el otro lo confirma o lo rechaza. Si lo rechaza, la administración decide. Si no responde en N días, se confirma solo (configurable).
- **Cancelar o reprogramar**: mientras el partido no haya empezado, cualquiera de los dos puede cancelar (con motivo) o proponer otra fecha, hora o cancha. La reserva se cancela y la cancha queda libre; el rival recibe correo y un aviso en su sesión. No se pierden puntos. La administración ve las cancelaciones y sus motivos en Partidos > Cancelados.
- **Correos**: nuevo reto, nuevo horario propuesto, reto aceptado/rechazado/cancelado, resultado por confirmar, resultado confirmado, disputa (también al correo de contacto del club).
- **Administración** (`/ranking/admin`, para administradores y asistentes con permiso de usuarios): categorías, puntos y reglas, ubicar jugadores en su categoría, revisar partidos y disputas, ajustes manuales de resultado (con motivo obligatorio y marcados a la vista de todos) y cerrar la temporada.
- **Resultados solo con reto y reserva**: un resultado solo se puede registrar en un reto aceptado con la cancha reservada, después de la hora del partido, por uno de los dos jugadores y una sola vez. El servidor lo valida aunque se fuerce la petición.

## Instalación

1. Copiar la carpeta `modulex/Ranking` dentro de `modulex/` de la instalación. Se carga sola.
2. Copiar también los seis archivos del sistema que cambian (enlaces y un aviso de PHP):
   - `module/Frontend/view/frontend/index/userpanel.online.phtml` (botón "Ranking" junto a "Mis reservas")
   - `module/Backend/view/backend/index/index.phtml` (entrada "Ranking" en Administración)
   - `data/res/i18n/es-CO/backend.php` (texto de esa entrada)
   - `src/Zend/Mvc/src/Router/Http/Part.php` (evita un aviso "Deprecated: trim()" en PHP 8.1+)
   - `module/Base/view/layout/layout.phtml` (aviso de retos en la sesión del jugador)
   - `module/Calendar/src/Calendar/View/Helper/Cell/Render/OccupiedForVisitors.php` (la casilla de un reto muestra "Reto #3A vs #5B" en vez de "Ocupado")
3. Abrir `/ranking` con un usuario. Las tablas `bs_rank_*` se crean solas la primera vez (también están en `data/schema.sql`), con tres categorías de ejemplo: Primera (A), Segunda (B) y Tercera (C).

Para desactivar el módulo basta con renombrar la carpeta a `!Ranking`. No modifica ninguna tabla existente: solo agrega tablas nuevas y reservas normales.

## Reglas por defecto (se cambian en la administración)

| Ajuste | Valor |
|---|---|
| Puntos por victoria | 3 |
| Puntos por derrota (por jugar) | 1 |
| Puntos por derrota por W.O. | 0 |
| Ascienden / descienden por categoría | 2 / 2 (máximo la mitad de la categoría) |
| Categorías de distancia para retar | 1 |
| Retos abiertos por jugador | 3 |
| Días para confirmar solo un resultado | 3 |

Desempate: puntos, partidos ganados, diferencia de sets, diferencia de games.
