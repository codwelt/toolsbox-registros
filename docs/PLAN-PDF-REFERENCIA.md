# PDF de matrícula igual al formato del cliente — plan de acción

> Formato por secciones (`template = enrollment`, `page_format = japanese` → `CompactEnrollmentPdf`).
> Análisis del 2026-12-07 sobre la versión **0.4.17**. Leer junto con [`../AGENTS.md`](../AGENTS.md) y la sección 8 de [`PLAN.md`](PLAN.md).
>
> Material de referencia en [`qa/pdf-referencia/`](qa/pdf-referencia/):
> - `referencia-cliente.pdf` / `.png`: formato que entregó el cliente. **Esta es la meta.**
> - `actual-0.4.17.pdf` / `actual-0.4.17-{0,1,2}.png`: lo que genera hoy el plugin (inscripción #7 de producción).

## 1. Objetivo

Que el PDF de una inscripción se vea como `referencia-cliente.png` **solo configurando el formulario desde el editor**, sin código a la medida del cliente. Todo lo nuevo debe ser genérico, opcional y, con sus valores por defecto, **no cambiar ningún PDF existente**.

## 2. Diagnóstico: qué falta

Tipo: **Bug** = defecto actual · **Config** = ya se puede, solo hay que configurarlo · **Nuevo** = requiere código.

### 2.1 Página y estructura
| # | Referencia | Actual (0.4.17) | Tipo |
|---|---|---|---|
| P1 | Una sola página alta (300 × 763,5 pt en el PDF del cliente, proporción 1 : 2,545 ≈ 612 × 1557 pt). | 3 páginas carta. | Nuevo: tamaño de página |
| P2 | Orden: datos → nivel → horario → **espacio de la institución** → **carta de bienvenida (sin título)** → aspectos logísticos → condiciones → **texto de cierre** → firmas. | Datos → aspectos → condiciones → «Información» (intro, con título y al final) → institución → validación → firmas. | Nuevo: orden de bloques |
| P3 | Sin números de página. | «Página N». | Nuevo: opción |
| P4 | Membrete solo arriba, marca de agua grande centrada. | El fondo se estira a toda la página: en una página alta se deformaría. | Nuevo: ajuste del fondo |

### 2.2 Encabezado
| # | Referencia | Actual | Tipo |
|---|---|---|---|
| H1 | «JAPONÉS 日本語» centrado en la franja, Latín con serifa y CJK en negrita. | «JAPONÉS» en DejaVu. | Config (0.4.17): equivalencias + fuentes |
| H2 | Dos líneas de título con serifa: «FORMATO DE INSCRIPCIÓN Y MATRÍCULA» / «PROGRAMA DE IDIOMA JAPONÉS **日本語**» (日本語 en rojo). | Título + subtítulo «FORMULARIO NUEVO». El subtítulo solo imprime **la primera línea** y usa siempre el tamaño de títulos de sección. | Nuevo: apariencia del subtítulo, todas sus líneas, variables y resaltado |
| H3 | No aparece el nombre del formulario. | «FORMULARIO NUEVO» impreso **dos veces** (subtítulo vacío → nombre del formulario, y otra vez debajo de la fecha). | Bug + Nuevo: opción para ocultarlo |
| H4 | Fecha «Fecha DD MM AAA» con marcador grande gris claro. | Marcador pequeño. | Nuevo (prioridad baja) |

### 2.3 Datos personales
| # | Referencia | Actual | Tipo |
|---|---|---|---|
| D1 | Caja **sin pestaña de título**. | Pestaña «INFORMACIÓN PERSONAL». | Nuevo: ocultar título de la caja |
| D2 | Varios datos por renglón: «Fecha de nacimiento ___ Edad ___», «Teléfono casa u oficina ___ Nombre padre, madre o acudiente ___». | Un dato por renglón. | Config (ancho del campo) + Nuevo: ancho propio en el PDF |
| D3 | Ayuda pequeña gris bajo la etiqueta («Para estudiantes menores de 18 años de edad»). | No se imprime la ayuda. | Nuevo: ayuda por campo |
| D4 | Solo la primera etiqueta en negrita; etiquetas con mayúsculas/minúsculas como se escribieron («MODALIDAD (presencial o virtual)»). | Todas iguales. | Config (`label_uppercase`) + Nuevo: negrita por campo |
| D5 | Renglones de unos 24 pt. | Unos 31 pt. | Config (`field_padding`, tamaños) |

### 2.4 Opciones («Nivel al que se inscribe»)
| # | Referencia | Actual | Tipo |
|---|---|---|---|
| O1 | Pestaña de la caja **centrada**, con el título del documento alineado a la izquierda. | Las pestañas siguen la alineación del título del documento. | Nuevo: alineación propia de títulos de sección |
| O2 | Títulos de grupo como pestaña ajustada al texto, con esquina redondeada. | Banda de ancho completo. | Config (`group_title_width = fit`, radio) |
| O3 | Opciones **por columnas** (Básico 1-2-3 en la primera columna, 4-5-Pre-intermedio en la segunda), casilla después del texto. | Por filas (Básico 1, Básico 2 / Básico 3, Básico 4…). | Nuevo: columnas y orden por campo |
| O4 | Sin filas alternadas en esta caja; sí en la de horario. | `options_striped` es global. | Nuevo: filas alternadas por campo |
| O5 | El campo «Curso» no se imprime (ya está en el encabezado). | Se imprime el grupo CURSO. | Nuevo: ocultar campo en el PDF |

### 2.5 Horario de clases
| # | Referencia | Actual | Tipo |
|---|---|---|---|
| G1 | **Cuadrícula**: filas = días (LUNES Y MIÉRCOLES…), columnas = horarios **alineados entre filas**, casilla después de la hora, filas alternadas grises. | `CompactEnrollmentPdf` no tiene cuadrícula: «Fila \| Opción» solo existe en el formato clásico (`EnrollmentPdf`, líneas ~491 y ~559). | Nuevo |
| G2 | Subtítulo de fila «INTENSIVO» pequeño en rojo bajo «LUNES A JUEVES». | — | Nuevo |
| G3 | Última fila «otro ☐ ________» para escribir. | — | Nuevo: línea «Otro» |
| G4 | No hay cajas separadas para «Días de clase» y «Modalidad»; la modalidad es una línea de texto en datos personales. | Cajas separadas. | Config (rehacer los campos del formulario) |

### 2.6 Espacio de la institución
| # | Referencia | Actual | Tipo |
|---|---|---|---|
| I1 | **Sin caja**: leyenda centrada gris «Espacio de uso exclusivo del Instituto», línea punteada, y renglones grandes «Profesor titular de grupo ____», «Fecha de inicio de clases ____», «Puntaje examen clasificatorio ____». | Caja con título; en producción no se imprime porque `office_fields` está vacío. | Config (`office_fields`) + Nuevo: estilo «líneas» |

### 2.7 Textos informativos
| # | Referencia | Actual | Tipo |
|---|---|---|---|
| T1 | Carta «Favor entregar este comunicado… ESTIMADOS ESTUDIANTES…» en caja **sin título**, antes de los aspectos. | `intro` sale al final, con el título «Información». | Nuevo: orden + caja sin título |
| T2 | Texto **justificado**, unos 7 pt, interlineado apretado. | Alineado a la izquierda, 8,5 pt. | Nuevo: alineación, tamaño e interlineado propios |
| T3 | **Negrita, subrayado y color dentro del párrafo** («**1.**», «**LA DURACIÓN DEL MÓDULO**», enlaces subrayados, líneas en azul). | Solo líneas completas en negrita. | Nuevo: texto enriquecido por tramos |
| T4 | Sublistas sangradas «a. b. c.» y viñetas con sangría colgante. | Viñeta «•» sola en una línea y el texto en la siguiente. | Bug + Nuevo |
| T5 | — | «Después / de / este / plazo»: cada palabra en un renglón. | **Bug**: los saltos de línea del código HTML (no `<br>`) se tratan como cortes |
| T6 | Bordes negros en las cajas de texto, grises en las de datos. | Un solo color de borde. | Nuevo: borde propio de las cajas de texto |
| T7 | Pestañas de título centradas. | Izquierda. | Ver O1 |
| T8 | Texto de cierre centrado antes de las firmas («Si estás de acuerdo… WhatsApp +57…»). | No existe. | Nuevo |

### 2.8 Firmas y validación
| # | Referencia | Actual | Tipo |
|---|---|---|---|
| F1 | Dos líneas de firma **sin caja ni título**. | Caja «FIRMAS». | Nuevo: estilo de firmas |
| F2 | No hay caja «VALIDACIÓN». | Caja con el consentimiento marcado. | Nuevo: ocultar campo en el PDF (O5) |

### 2.9 Tipografía y detalles
| # | Referencia | Actual | Tipo |
|---|---|---|---|
| Y1 | Cuerpo en una sans (tipo Myriad), títulos con serifa. | Todo en DejaVu Sans, salvo título y encabezado. | Nuevo: fuente del cuerpo y de los títulos de sección |
| Y2 | Negrita real. | Negrita simulada con trazo. | Nuevo (prioridad baja): archivo de fuente para negritas |
| Y3 | — | Cada título de caja aparece **dos veces** en la capa de texto (al copiar o buscar en el PDF). `section_title()` se llama en `card_start()` y otra vez en `card_end()` (~línea 983) para pintarlo encima del recuadro. | Bug |

## 3. Reglas para toda la implementación

1. **Compatibilidad**: cada ajuste nuevo tiene un valor por defecto que reproduce el comportamiento actual. Antes de empezar, guarda las secuencias de contenido (`all_content()` en las pruebas) de 3 PDF de fixture: secciones con membrete, secciones sin membrete y clásico. Al final de cada fase, con los valores por defecto, deben ser idénticas salvo lo que corrijan los bugs de la Fase A (documenta esa diferencia).
2. **Dónde vive cada ajuste**:
   - Diseño del documento → `PdfDesign::defaults()` / `normalize()`, con conversión del POST en `FormEditorPage::settings_input()`.
   - Estilo gráfico → `PdfStyle::schema()`. Aparece solo en «Todos los detalles» y, si encaja, en «Ajustes rápidos».
   - Por campo → nueva clave `pdf` del campo. `Field::fromArray()` reconstruye el campo con claves permitidas: hay que añadirla allí y en `normalize` de `builder.js`.
3. **Validación estricta**: listas cerradas, rangos y tipos, igual que hoy. Un valor inválido lanza `InvalidArgumentException` con un mensaje en español claro para el administrador.
4. **Editor**:
   - Cada control va en el paso que le corresponde (ver §5), con ayuda de una línea.
   - Debe guardarse con el guardado en segundo plano, sin recargar.
   - Si un ajuste se puede previsualizar (vista previa del estilo, esquema de página, vista previa del encabezado), la vista previa lo refleja.
   - Las comprobaciones de `runChecks()` avisan de configuraciones incoherentes.
5. **Convenciones** de `AGENTS.md`: tipado estricto, WPCS, cadenas traducibles en español, JS sin compilación, sin dependencias nuevas.
6. **Por fase**:
   - sube la versión (`toolsbox-registros.php` ×2 y `readme.txt`; empieza en **0.4.18**);
   - añade una fila a la tabla «Estado» de `PLAN.md`;
   - pasa todas las pruebas (§7).

## 4. Fases

Prioridad: **P1** = imprescindible para parecerse a la referencia · **P2** = acerca el detalle · **P3** = opcional.

### Fase A — Errores (P1)
- **A1 · Texto enriquecido** (`PdfRichText`):
  - En HTML, todo espacio en blanco del código fuente (saltos, tabulaciones) es un espacio. Solo `<br>` y los bloques cortan línea. El texto plano sin etiquetas conserva sus saltos, como hoy.
  - Una línea que solo contiene un marcador (`•`, `·`, `-`, `▪`, `o`) se une a la línea siguiente como viñeta.
  - Un párrafo que empieza con viñeta tecleada (`• texto`) se convierte en elemento de lista.
  - Prueba con el HTML real de producción: copia el contenido de «Condiciones de la matrícula» del formulario de idiomas que imprime «Después / de / este / plazo».
- **A2 · Nombre del formulario duplicado**:
  - La detección de duplicado debe comparar con el subtítulo **resuelto** (si está vacío, el subtítulo ya es el nombre del formulario).
  - Ver también D1 de la Fase D.
- **A3 · Título de caja duplicado en la capa de texto**:
  - El recuadro se inserta debajo con `insert_at()` y el título se dibuja **una sola vez**.
  - Prueba: `substr_count` del título en el texto extraído es 1 por caja y por página.

### Fase B — Página y estructura (P1)
- **B1 · Tamaño de página** (`PdfDesign`):
  - Nueva clave `page_size`: `letter` (612×792, por defecto), `legal` (612×1008), `oficio` (612×936), `a4` (595,28×841,89) o `custom`.
  - Nueva clave `page_height` (entero 792–2000, por defecto 792, solo para `custom`). Ayuda del editor: «Para un formato de una sola hoja larga como el del cliente, usa Personalizado con unos 1550 pt».
  - `CompactEnrollmentPdf`: sustituir las constantes `PAGE_WIDTH`, `PAGE_HEIGHT` y `WIDTH` por propiedades. Revisar todo cálculo con 792 o 612 fijos: pie, `ensure()`, marca de agua, `letterhead_bottom()`, encabezado.
  - El formato clásico puede quedarse en carta; documenta la decisión.
  - El esquema de página del Paso 5 usa la proporción real.
- **B2 · Ajuste del fondo** — nueva clave `background_fit`:
  - `page` (por defecto): igual que hoy.
  - `top`: ancho completo y alto proporcional, pegado arriba. Hace falta `PdfDocument::background()` con alto o un nuevo `photo()` a ancho completo.
  - La marca de agua se centra según el alto real de la página.
- **B3 · Orden de las partes** — nueva clave `block_order`:
  - Lista con las claves `fields`, `office`, `intro`, `logistics`, `conditions`, `terms`, `consent`, `closing`, `signatures`.
  - Por defecto, el orden actual: `fields, logistics, conditions, intro, terms, office, consent, signatures`, con `closing` antes de `signatures`.
  - Validación: permutación exacta de las claves conocidas; si falta alguna, se añade al final en su orden por defecto.
  - Editor: lista ordenable (`jquery-ui-sortable`, ya cargado) con flechas de teclado, en el Paso 3.
- **B4 · Números de página** — nueva clave `page_numbers` (bool, `true`).
- **B5 · Caja de la introducción**: si `intro` no tiene un título «## », la caja va **sin pestaña**. Hoy usa el título «Información»; con los valores por defecto debe seguir igual. Por eso hace falta la nueva clave `intro_title` (texto, por defecto «Información»; vacío = sin pestaña).

### Fase C — Campos, opciones y cuadrícula (P1)
- **C1 · Opciones por campo en el PDF** (`field['pdf']`, todas opcionales; si no existen, se aplican estos valores por defecto):

  | Clave | Valores | Por defecto | Efecto |
  |---|---|---|---|
  | `hidden` | bool | `false` | No imprimir el campo (p. ej. «Curso» si ya va en el encabezado, o el consentimiento). |
  | `width` | `inherit`, `full`, `half`, `third`, `two_thirds` | `inherit` | Ancho en el PDF independiente del formulario web. |
  | `help` | bool | `false` | Imprimir la ayuda del campo en letra pequeña gris bajo la etiqueta (D3). |
  | `label_bold` | `inherit`, `yes`, `no` | `inherit` | Negrita de la etiqueta (D4). |
  | `columns` | 0 (auto), 1–4 | 0 | Columnas de las opciones. |
  | `column_order` | `rows`, `columns` | `rows` | Orden de las opciones al repartirlas (O3). |
  | `striped` | `inherit`, `yes`, `no` | `inherit` | Filas alternadas (O4). |
  | `other_line` | bool | `false` | Añade al final «Otro ☐ ______» (G3). La etiqueta «Otro» es traducible. |

  - Para los campos «Título» (`heading`): `hide_title` (bool) = caja sin pestaña (D1).
  - Editor: sección plegable **«En el PDF»** dentro de la tarjeta del campo, que muestra solo las opciones que aplican al tipo de campo. El resumen de la tarjeta muestra un chip «Oculto en el PDF» cuando corresponde.
- **C2 · Cuadrícula en el formato por secciones**:
  - Se activa cuando todas las opciones de un campo de opciones usan la forma «Fila | Opción».
  - Las filas aparecen en el orden de la primera aparición.
  - La columna *n* de todas las filas comparte la misma x, con el ancho de la opción más larga en esa posición.
  - Etiqueta de fila en negrita mayúscula, a ancho fijo según la fila más larga.
  - Casilla después del texto, filas alternadas según `striped` o el estilo global, y `other_line` al final.
  - **Subtítulo de fila**: «Lunes a jueves // Intensivo» imprime «Intensivo» debajo, pequeño (`label_size - 1,5`), en el color de acento y con cursiva simulada (G2).
  - Si no cabe, se reduce el tamaño de las opciones hasta `option_size - 2` y, si aun así no cabe, la fila continúa en una segunda línea.
  - Reutilizar el análisis de `EnrollmentPdf` si sirve, pero sin cambiar su resultado.

### Fase D — Encabezado (P1, salvo donde se indica)
- **D1** — `show_form_title` (bool, `true`): línea con el nombre del formulario bajo la fecha.
- **D2 · Subtítulo con apariencia propia**:
  - Imprime **todas** sus líneas (hoy solo la primera).
  - Claves `subtitle_font_id` (0 = la del título), `subtitle_size` (0 = automático), `subtitle_color` (vacío = actual), `subtitle_bold` y `subtitle_uppercase` (por defecto como hoy).
  - Editor: bloque «Apariencia del subtítulo» igual al del título, con muestra en vivo.
- **D3 · Variables** en título, subtítulo y equivalencias del encabezado:
  - `{curso}` = texto resuelto por `PdfHeaderLabel` con sus equivalencias.
  - `{field:KEY}` = respuesta del campo (etiqueta de la opción).
  - En el PDF de ejemplo las variables quedan vacías y se eliminan los espacios sobrantes.
  - El inserter de datos del editor (`data-tbreg-merge-target`) sirve también para estos campos.
- **D4 · Resaltado en línea** — `[[texto]]` imprime ese tramo en `highlight_color` (vacío = color de títulos de sección). Ejemplo: «Programa de idioma japonés [[日本語]]».
- **D5 · Alineación de los títulos de sección** — nuevo estilo `section_title_alignment` (`inherit`, `left`, `center`, `right`; `inherit` = hoy) en Estilo → Cajas de sección y en Ajustes rápidos.
- **D6 (P3) · Marcador de la fecha** — `date_placeholder` (texto, por defecto «DD / MM / AAAA») y `date_placeholder_size`.

### Fase E — Textos informativos (P1: E1, E2, E5, E6 · P2: el resto)
- **E1 · Tramos con formato**:
  - `PdfRichText` produce, además de `lines()` (que se conserva por compatibilidad), bloques con tramos `{text, bold, italic, underline, color}`.
  - Fuentes: `strong`/`b`, `em`/`i`, `u`, y `span style` con `font-weight:bold|700`, `font-style:italic`, `text-decoration:underline` y `color:#hex` o `rgb()`.
  - Los colores se sanitizan; los ilegibles se ignoran.
  - `PdfDocument`: cursiva simulada con matriz inclinada (`1 0 0.21 1 x y Tm`) y subrayado con línea bajo la base.
  - El corte de líneas trabaja sobre tramos sin perder el formato.
- **E2 · Alineación de los textos informativos** — `info_alignment` (`inherit`, `left`, `justify`, `center`):
  - Justificado = repartir el espacio entre palabras, excepto en la última línea del párrafo.
  - Las fuentes CID ignoran `Tw`: hay que posicionar cada palabra.
- **E3 · Listas**:
  - Sangría colgante.
  - `ol` con `type` `a`/`A`/`i`/`I`.
  - Listas anidadas con sangría por nivel.
  - Párrafos que empiezan por «a.», «b.»… se tratan como sublista solo si vienen de una lista.
- **E4 · Medidas propias** (estilo): `info_text_size` (0 = `text_size`), `info_line_height` (1,0–2,0; por defecto el actual) y `info_paragraph_gap`.
- **E5 · Borde de las cajas de texto** — `text_card_border_color` (vacío = como las demás) y `text_card_border_width` (vacío = como las demás).
- **E6 · Texto de cierre** — `closing_text` (textarea, centrado, antes de las firmas, sin caja, `text_size`). Se ubica con `block_order`.

### Fase F — Institución y firmas (P1)
- **F1 · Espacio de la institución** — `office_style`:
  - `box`: por defecto, como hoy.
  - `lines`: sin caja, con la leyenda `office_title` centrada, pequeña y gris (por defecto «Espacio de uso exclusivo de la institución»), una línea punteada y renglones «Etiqueta ______».
  - El tamaño de la etiqueta lo fija `office_label_size` (por defecto `text_size + 2`).
  - `PdfDocument` necesita líneas punteadas (operador `d`).
- **F2 · Firmas** — `signature_style`:
  - `box`: por defecto.
  - `lines`: sin caja ni título, líneas repartidas a lo ancho y etiquetas centradas debajo.

### Fase G — Fuentes (P2)
- **G1 · Fuentes del cuerpo y de los títulos de sección**:
  - `body_font_id`: etiquetas, respuestas, opciones y textos.
  - `section_font_id`: pestañas y títulos de grupo.
  - Ambas con respaldo por carácter a la del título y luego a DejaVu, como hace `PdfHeaderLabel`.
  - Todas las llamadas de `CompactEnrollmentPdf` que hoy usan `F1` implícita (`text`, `width`, `wrap`, `fit`, `aligned_text`) deben recibir la fuente correcta. Si no, las medidas no coinciden con lo dibujado.
- **G2 · Cursiva simulada** (ya incluida en E1): sirve para el subtítulo de fila de la cuadrícula.
- **G3 (P3) · Negrita real** — `bold_font_id`: si existe, se usa en lugar del trazo para todo texto en negrita del cuerpo.

## 5. Dónde va cada control en el editor (pestaña «3. Comprobante PDF»)

| Paso | Controles nuevos |
|---|---|
| Paso 1 · Tipo | — |
| Paso 2 · Membrete, logo y colores | Tamaño de página y alto personalizado (B1), ajuste del fondo (B2), «Mostrar nombre del formulario» (D1), apariencia del subtítulo (D2), color de resaltado (D4). Ayuda sobre variables y `[[ ]]` junto a título, subtítulo y equivalencias. |
| Paso 3 · Qué incluye | Orden de las partes (B3), números de página (B4), título de la introducción (B5), texto de cierre (E6), estilo del espacio de la institución y su leyenda (F1), estilo de firmas (F2). |
| Paso 4 · Estilo de las cajas | Alineación de títulos de sección (D5, también en Ajustes rápidos), textos informativos: alineación, tamaño, interlineado y separación (E2, E4), borde de las cajas de texto (E5), fuentes del cuerpo, de los títulos de sección y de negrita (G1, G3). |
| Paso 5 · Márgenes | El esquema de página usa el tamaño real (B1). |
| Campos → tarjeta del campo | Sección «En el PDF» (C1) y ayuda de la sintaxis «Fila \| Opción» y «Fila // Subtítulo» en las opciones (C2). |

Comprobaciones nuevas en la revisión (`runChecks()`):
- `{field:KEY}` apunta a un campo que no existe → error.
- El campo del encabezado está oculto en el PDF → nada, es válido.
- Una cuadrícula mezcla opciones con y sin «|» → aviso.
- `page_size = custom` con un alto fuera de rango → error.

## 6. Receta de configuración para el formato del cliente (para verificar)

Aplicarla al formulario local 5 con un script de QA en `docs/qa/pdf-referencia/` (ver §7):

1. **Encabezado**:
   - fuentes: serifa libre (EB Garamond `.ttf`) para título y encabezado, y Noto Sans JP `.ttf` como fuente del cuerpo de respaldo para CJK;
   - `header_field` = Curso, con `header_map` «Japonés = Japonés 日本語», centrado y en blanco;
   - título «Formato de inscripción y matrícula», subtítulo «Programa de idioma {curso}» con `[[日本語]]` resaltado (o `{field:…}` con su equivalencia);
   - `show_form_title = false`.
2. **Página**: `page_size = custom`, `page_height ≈ 1550`, `background_fit = top`, `page_numbers = false`.
3. **Datos personales**:
   - el título de la sección tiene `hide_title`;
   - «Fecha de nacimiento» y «Edad», y «Teléfono casa u oficina» y «Nombre del acudiente», van a medio ancho en el PDF;
   - el acudiente tiene `help` activado;
   - la etiqueta «Nombre(s) y apellidos» va en negrita;
   - `label_uppercase = false`.
4. **Nivel**: dos campos a medio ancho («Básico» y «Programas especiales»), con `columns = 2` y `column_order = columns`, `striped = no`, `group_title_width = fit` con radio, y la pestaña centrada (`section_title_alignment = center`).
5. **Horario**: un solo campo de casillas con opciones «Lunes y miércoles | 7:00 A.M. a 9:00 A.M.»…, «Lunes a jueves // Intensivo | …», con `other_line` y `striped = yes`. «Curso» y consentimiento llevan `hidden`.
6. **Institución**: `office_style = lines`, con las tres líneas del cliente.
7. **Partes**: `block_order` = fields, office, intro, logistics, conditions, terms, closing, signatures. `intro_title` vacío. `closing_text` con el texto de WhatsApp. `signature_style = lines`.
8. **Textos**: `info_alignment = justify`, `info_text_size ≈ 7`, `info_line_height ≈ 1,15`, bordes de las cajas de texto negros, pestañas centradas.

## 7. Verificación

- Comandos por fase:
  ```bash
  php -l <archivo>
  vendor/bin/phpcs
  TBREG_RUN_INTEGRATION=1 TBREG_EDITOR_FIXTURE_DIR=<dir> vendor/bin/phpunit
  TBREG_JSDOM_PATH="/Users/user/Proyectos/web homlity/node_modules/jsdom" TBREG_EDITOR_FIXTURE_DIR=<dir> node --test tests/JavaScript/builder.test.cjs tests/JavaScript/editor-contrast.test.cjs
  ```
  Si `dom-settings-post.json` quedó viejo, corre PHPUnit, después las pruebas JS y otra vez PHPUnit.
- **Pruebas mínimas por fase**:
  - unitarias de validación (valores válidos e inválidos de cada clave nueva);
  - de renderizado, sobre posiciones y operadores en `all_content()` (cuadrícula alineada, orden de bloques, justificado, tramos en negrita/cursiva/subrayado/color, página alta, títulos sin duplicar);
  - JS para cada control nuevo (envío en `FormData`, vista previa, comprobaciones);
  - regresión de compatibilidad (§3.1).
- **QA visual**:
  - `docs/qa/pdf-referencia/configurar-referencia.php` aplica la receta del §6 al formulario 5 local, sin tocar otros formularios, y genera `docs/qa/pdf-referencia/resultado-<versión>.pdf` y `.png` (`magick -density 110`).
  - Compara con `referencia-cliente.png` y documenta en `PLAN.md` las diferencias que queden.
  - Si el script crea adjuntos de fuentes, los borra al terminar.
- **Criterio de cierre**:
  - la inscripción de prueba cabe en **una página**;
  - sigue el orden y la estructura de la referencia;
  - no tiene títulos duplicados ni palabras sueltas por renglón;
  - el texto informativo está justificado y conserva negritas y subrayados;
  - las pruebas pasan y phpcs no da errores nuevos.
