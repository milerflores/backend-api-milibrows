<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $this->down();

        DB::unprepared(<<<'SQL'
CREATE PROCEDURE validar_horario_servicio(
    IN p_id BIGINT UNSIGNED,
    IN p_cita BIGINT UNSIGNED,
    IN p_servicio BIGINT UNSIGNED,
    IN p_empleado BIGINT UNSIGNED,
    IN p_hora TIME,
    IN p_duracion INT,
    IN p_estado VARCHAR(50)
)
BEGIN
    DECLARE v_fecha DATE;
    DECLARE v_estado VARCHAR(50);
    DECLARE v_empleado BIGINT UNSIGNED;
    DECLARE v_conflicto BIGINT UNSIGNED DEFAULT NULL;
    DECLARE CONTINUE HANDLER FOR NOT FOUND SET v_conflicto = NULL;

    SELECT fecha, estado INTO v_fecha, v_estado FROM citas WHERE id = p_cita FOR SHARE;
    SELECT id INTO v_empleado FROM empleados WHERE id = p_empleado FOR UPDATE;

    IF v_estado = 'confirmada' AND p_estado IN ('pendiente','en_proceso','realizado')
       AND NOT EXISTS (SELECT 1 FROM servicios_por_empleado WHERE id_empleado = p_empleado AND id_servicio = p_servicio) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'El empleado no esta habilitado para el servicio.';
    END IF;

    IF v_estado = 'confirmada' AND p_estado IN ('pendiente','en_proceso','realizado') THEN
        SELECT s.id INTO v_conflicto
        FROM servicios_cita s
        JOIN citas c ON c.id = s.id_cita
        WHERE s.id <> p_id
          AND s.id_empleado = p_empleado
          AND c.fecha = v_fecha
          AND c.estado = 'confirmada'
          AND s.estado_servicio IN ('pendiente','en_proceso','realizado')
          AND TIME_TO_SEC(s.hora_inicio) < TIME_TO_SEC(p_hora) + p_duracion * 60
          AND TIME_TO_SEC(s.hora_inicio) + s.duracion_minutos * 60 > TIME_TO_SEC(p_hora)
        LIMIT 1;
        IF v_conflicto IS NOT NULL THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'El empleado tiene otro servicio en el intervalo reservado.';
        END IF;
    END IF;
END
SQL);

        DB::unprepared(<<<'SQL'
CREATE TRIGGER citas_validar_actualizacion BEFORE UPDATE ON citas FOR EACH ROW
BEGIN
    DECLARE v_conflicto BIGINT UNSIGNED DEFAULT NULL;
    DECLARE CONTINUE HANDLER FOR NOT FOUND SET v_conflicto = NULL;

    IF NEW.id_cliente <> OLD.id_cliente AND EXISTS (SELECT 1 FROM cobros WHERE id_cita = OLD.id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Una cita con cobros conserva su cliente para mantener los puntos vinculados.';
    END IF;

    IF NOT (NEW.id_nivel <=> OLD.id_nivel) AND EXISTS (
        SELECT 1 FROM cobros co
        LEFT JOIN anulaciones_cobro ac ON ac.id_cobro = co.id
        WHERE co.id_cita = OLD.id AND ac.id_cobro IS NULL
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Una cita con cobros vigentes conserva su nivel de fidelizacion.';
    END IF;

    IF NEW.numero_revision < OLD.numero_revision THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'El numero de revision de una cita no puede retroceder.';
    END IF;

    IF NEW.estado = 'completada' AND (
        EXISTS (SELECT 1 FROM servicios_cita WHERE id_cita = OLD.id AND estado_servicio IN ('pendiente','en_proceso'))
        OR NOT EXISTS (SELECT 1 FROM servicios_cita WHERE id_cita = OLD.id AND estado_servicio = 'realizado')
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Para completar la cita deben resolverse todos sus servicios y realizarse al menos uno.';
    END IF;

    IF NEW.estado = 'confirmada' AND (NEW.fecha <> OLD.fecha OR NEW.estado <> OLD.estado) THEN
        SELECT propio.id INTO v_conflicto
        FROM servicios_cita propio
        JOIN servicios_cita otro ON otro.id_empleado = propio.id_empleado AND otro.id_cita <> OLD.id
        JOIN citas c ON c.id = otro.id_cita
        WHERE propio.id_cita = OLD.id
          AND c.fecha = NEW.fecha
          AND c.estado = 'confirmada'
          AND propio.estado_servicio IN ('pendiente','en_proceso','realizado')
          AND otro.estado_servicio IN ('pendiente','en_proceso','realizado')
          AND TIME_TO_SEC(otro.hora_inicio) < TIME_TO_SEC(propio.hora_inicio) + propio.duracion_minutos * 60
          AND TIME_TO_SEC(otro.hora_inicio) + otro.duracion_minutos * 60 > TIME_TO_SEC(propio.hora_inicio)
        LIMIT 1;
        IF v_conflicto IS NOT NULL THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'La nueva fecha de la cita produce un conflicto de horarios.';
        END IF;
    END IF;
END
SQL);

        DB::unprepared(<<<'SQL'
CREATE TRIGGER servicios_cita_validar_insertar BEFORE INSERT ON servicios_cita FOR EACH ROW
BEGIN
    CALL validar_horario_servicio(COALESCE(NEW.id, 0), NEW.id_cita, NEW.id_servicio, NEW.id_empleado, NEW.hora_inicio, NEW.duracion_minutos, NEW.estado_servicio);
END
SQL);

        DB::unprepared(<<<'SQL'
CREATE TRIGGER servicios_cita_validar_actualizar BEFORE UPDATE ON servicios_cita FOR EACH ROW
BEGIN
    IF EXISTS (
        SELECT 1 FROM cobros co
        LEFT JOIN anulaciones_cobro ac ON ac.id_cobro = co.id
        WHERE co.id_cita = OLD.id_cita AND ac.id_cobro IS NULL
    ) AND (
        NEW.precio_lista <> OLD.precio_lista
        OR NEW.monto_descuento_automatico <> OLD.monto_descuento_automatico
        OR NEW.estado_servicio <> OLD.estado_servicio
        OR NEW.id_cita <> OLD.id_cita
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Los servicios cobrados conservan sus precios, descuentos y resultados.';
    END IF;

    IF (NEW.precio_lista <> OLD.precio_lista OR NEW.monto_descuento_automatico <> OLD.monto_descuento_automatico)
       AND EXISTS (
           SELECT 1 FROM descuentos_manuales_servicio dm
           WHERE dm.id_servicio_cita = OLD.id
             AND dm.monto > (NEW.precio_lista - NEW.monto_descuento_automatico)
       ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'El descuento manual existente excede el nuevo precio restante del servicio.';
    END IF;

    IF NEW.id_cita <> OLD.id_cita
       OR NEW.id_servicio <> OLD.id_servicio
       OR NEW.id_empleado <> OLD.id_empleado
       OR NEW.hora_inicio <> OLD.hora_inicio
       OR NEW.duracion_minutos <> OLD.duracion_minutos
       OR NEW.estado_servicio <> OLD.estado_servicio THEN
        CALL validar_horario_servicio(OLD.id, NEW.id_cita, NEW.id_servicio, NEW.id_empleado, NEW.hora_inicio, NEW.duracion_minutos, NEW.estado_servicio);
    END IF;
END
SQL);

        DB::unprepared(<<<'SQL'
CREATE TRIGGER descuentos_manuales_validar_insertar BEFORE INSERT ON descuentos_manuales_servicio FOR EACH ROW
BEGIN
    DECLARE v_cita BIGINT UNSIGNED;
    DECLARE v_restante DECIMAL(12,2);

    SELECT id_cita, (precio_lista - monto_descuento_automatico)
    INTO v_cita, v_restante
    FROM servicios_cita
    WHERE id = NEW.id_servicio_cita;

    IF NEW.monto > v_restante THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'El descuento manual no puede superar el precio restante del servicio.';
    END IF;

    IF EXISTS (
        SELECT 1 FROM cobros co
        LEFT JOIN anulaciones_cobro ac ON ac.id_cobro = co.id
        WHERE co.id_cita = v_cita AND ac.id_cobro IS NULL
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'No se pueden aplicar descuentos manuales a una cita con cobros vigentes.';
    END IF;
END
SQL);

        DB::unprepared(<<<'SQL'
CREATE TRIGGER descuentos_manuales_validar_actualizar BEFORE UPDATE ON descuentos_manuales_servicio FOR EACH ROW
BEGIN
    DECLARE v_cita BIGINT UNSIGNED;
    DECLARE v_restante DECIMAL(12,2);

    SELECT id_cita, (precio_lista - monto_descuento_automatico)
    INTO v_cita, v_restante
    FROM servicios_cita
    WHERE id = NEW.id_servicio_cita;

    IF NEW.monto > v_restante THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'El descuento manual no puede superar el precio restante del servicio.';
    END IF;

    IF EXISTS (
        SELECT 1 FROM cobros co
        LEFT JOIN anulaciones_cobro ac ON ac.id_cobro = co.id
        WHERE co.id_cita = v_cita AND ac.id_cobro IS NULL
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'No se pueden modificar descuentos manuales de una cita con cobros vigentes.';
    END IF;
END
SQL);

        DB::unprepared(<<<'SQL'
CREATE TRIGGER historial_cita_validar_insertar BEFORE INSERT ON historial_cita FOR EACH ROW
BEGIN
    IF NOT EXISTS (SELECT 1 FROM citas WHERE id = NEW.id_cita AND numero_revision = NEW.numero_revision) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'La revision del historial debe coincidir con la revision actual de la cita.';
    END IF;
END
SQL);

        DB::unprepared(<<<'SQL'
CREATE TRIGGER cobros_con_puntos_inmutables BEFORE UPDATE ON cobros FOR EACH ROW
BEGIN
    IF (NEW.id_cita <> OLD.id_cita OR NEW.importe <> OLD.importe)
       AND EXISTS (SELECT 1 FROM movimientos_puntos WHERE id_cobro = OLD.id) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'El cobro tiene puntos emitidos; anule el pago en lugar de modificar su origen o importe.';
    END IF;
END
SQL);

        DB::unprepared(<<<'SQL'
CREATE TRIGGER puntos_validar_cliente BEFORE INSERT ON movimientos_puntos FOR EACH ROW
BEGIN
    IF NEW.id_cobro IS NOT NULL AND NOT EXISTS (
        SELECT 1
        FROM cobros co
        JOIN citas c ON c.id = co.id_cita
        LEFT JOIN anulaciones_cobro ac ON ac.id_cobro = co.id
        WHERE co.id = NEW.id_cobro
          AND c.id_cliente = NEW.id_cliente
          AND (NEW.tipo <> 'ganado' OR ac.id_cobro IS NULL)
          AND (NEW.tipo <> 'reversion' OR ac.id_cobro IS NOT NULL)
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'El cliente o estado de los puntos no corresponde al cobro.';
    END IF;
END
SQL);

        DB::unprepared(<<<'SQL'
CREATE TRIGGER movimientos_puntos_no_actualizar BEFORE UPDATE ON movimientos_puntos FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Los movimientos de puntos no se editan. Registre un movimiento de ajuste.'
SQL);

        DB::unprepared(<<<'SQL'
CREATE TRIGGER movimientos_puntos_no_eliminar BEFORE DELETE ON movimientos_puntos FOR EACH ROW
SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Los movimientos de puntos no se eliminan. Registre una reversion o ajuste.'
SQL);

        DB::unprepared(<<<'SQL'
CREATE TRIGGER niveles_no_eliminar_inicial BEFORE DELETE ON niveles_fidelizacion FOR EACH ROW
BEGIN
    IF OLD.puntos_minimos = 0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'El nivel inicial (0 puntos) no se puede eliminar.';
    END IF;
END
SQL);

        DB::unprepared(<<<'SQL'
CREATE TRIGGER asignaciones_insumos_validar_insertar BEFORE INSERT ON asignaciones_insumos FOR EACH ROW
BEGIN
    DECLARE v_insumo_salida BIGINT UNSIGNED;
    DECLARE v_cant_salida INT;
    DECLARE v_tipo_salida VARCHAR(20);

    SELECT id_insumo, variacion_cantidad, tipo_movimiento
    INTO v_insumo_salida, v_cant_salida, v_tipo_salida
    FROM movimientos_inventario
    WHERE id = NEW.id_movimiento;

    IF v_tipo_salida <> 'salida' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'La asignacion debe vincularse a un movimiento de salida.';
    END IF;

    IF NEW.id_movimiento_devolucion IS NOT NULL AND NOT EXISTS (
        SELECT 1 FROM movimientos_inventario
        WHERE id = NEW.id_movimiento_devolucion
          AND tipo_movimiento = 'devolucion'
          AND id_insumo = v_insumo_salida
          AND variacion_cantidad > 0
          AND variacion_cantidad <= -v_cant_salida
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'El movimiento de devolucion no coincide con el insumo o cantidad asignada.';
    END IF;
END
SQL);

        DB::unprepared(<<<'SQL'
CREATE TRIGGER asignaciones_insumos_validar_actualizar BEFORE UPDATE ON asignaciones_insumos FOR EACH ROW
BEGIN
    DECLARE v_insumo_salida BIGINT UNSIGNED;
    DECLARE v_cant_salida INT;
    DECLARE v_tipo_salida VARCHAR(20);

    SELECT id_insumo, variacion_cantidad, tipo_movimiento
    INTO v_insumo_salida, v_cant_salida, v_tipo_salida
    FROM movimientos_inventario
    WHERE id = NEW.id_movimiento;

    IF v_tipo_salida <> 'salida' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'La asignacion debe vincularse a un movimiento de salida.';
    END IF;

    IF NEW.id_movimiento_devolucion IS NOT NULL AND NOT EXISTS (
        SELECT 1 FROM movimientos_inventario
        WHERE id = NEW.id_movimiento_devolucion
          AND tipo_movimiento = 'devolucion'
          AND id_insumo = v_insumo_salida
          AND variacion_cantidad > 0
          AND variacion_cantidad <= -v_cant_salida
    ) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'El movimiento de devolucion no coincide con el insumo o cantidad asignada.';
    END IF;
END
SQL);

        DB::unprepared(<<<'SQL'
CREATE PROCEDURE guardar_servicio_reservado(
    IN p_id BIGINT UNSIGNED,
    IN p_cita BIGINT UNSIGNED,
    IN p_servicio BIGINT UNSIGNED,
    IN p_empleado BIGINT UNSIGNED,
    IN p_hora TIME,
    IN p_duracion SMALLINT UNSIGNED,
    IN p_lista DECIMAL(12,2),
    IN p_automatico DECIMAL(12,2)
)
BEGIN
    DECLARE v_fecha DATE;
    DECLARE v_estado VARCHAR(50);
    DECLARE v_id BIGINT UNSIGNED;
    DECLARE v_empleado BIGINT UNSIGNED;
    DECLARE v_conflicto BIGINT UNSIGNED DEFAULT NULL;
    DECLARE CONTINUE HANDLER FOR NOT FOUND SET v_conflicto = NULL;
    DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;

    SET TRANSACTION ISOLATION LEVEL READ COMMITTED;
    START TRANSACTION;
    SELECT fecha, estado INTO v_fecha, v_estado FROM citas WHERE id = p_cita FOR UPDATE;
    SELECT id INTO v_empleado FROM empleados WHERE id = p_empleado FOR UPDATE;
    IF v_fecha IS NULL OR v_empleado IS NULL THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'No existe la cita o el empleado.';
    END IF;
    IF COALESCE(p_id, 0) <> 0 AND NOT EXISTS (SELECT 1 FROM servicios_cita WHERE id = p_id AND id_cita = p_cita) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'El servicio reservado no pertenece a la cita.';
    END IF;
    IF v_estado = 'confirmada' THEN
        SELECT s.id INTO v_conflicto
        FROM servicios_cita s
        JOIN citas c ON c.id = s.id_cita
        WHERE s.id <> COALESCE(p_id, 0)
          AND s.id_empleado = p_empleado
          AND c.fecha = v_fecha
          AND c.estado = 'confirmada'
          AND s.estado_servicio IN ('pendiente','en_proceso','realizado')
          AND TIME_TO_SEC(s.hora_inicio) < TIME_TO_SEC(p_hora) + p_duracion * 60
          AND TIME_TO_SEC(s.hora_inicio) + s.duracion_minutos * 60 > TIME_TO_SEC(p_hora)
        LIMIT 1 FOR UPDATE;
        IF v_conflicto IS NOT NULL THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'El empleado tiene otro servicio en el horario solicitado.';
        END IF;
    END IF;

    IF COALESCE(p_id, 0) = 0 THEN
        INSERT INTO servicios_cita (id_cita, id_servicio, id_empleado, hora_inicio, duracion_minutos, precio_lista, monto_descuento_automatico)
        VALUES (p_cita, p_servicio, p_empleado, p_hora, p_duracion, p_lista, p_automatico);
        SET v_id = LAST_INSERT_ID();
    ELSE
        UPDATE servicios_cita
        SET id_servicio = p_servicio,
            id_empleado = p_empleado,
            hora_inicio = p_hora,
            duracion_minutos = p_duracion,
            precio_lista = p_lista,
            monto_descuento_automatico = p_automatico
        WHERE id = p_id;
        SET v_id = p_id;
    END IF;
    COMMIT;
    SELECT v_id AS id_servicio_cita;
END
SQL);

        DB::unprepared(<<<'SQL'
CREATE PROCEDURE reprogramar_fecha_cita(
    IN p_cita BIGINT UNSIGNED,
    IN p_fecha DATE,
    IN p_usuario BIGINT UNSIGNED,
    IN p_motivo TEXT
)
BEGIN
    DECLARE v_fin INT DEFAULT 0;
    DECLARE v_empleado BIGINT UNSIGNED;
    DECLARE v_bloqueo BIGINT UNSIGNED;
    DECLARE v_conflicto BIGINT UNSIGNED DEFAULT NULL;
    DECLARE v_fecha DATE;
    DECLARE v_revision INT UNSIGNED;
    DECLARE v_estado VARCHAR(50);
    DECLARE profesionales CURSOR FOR SELECT DISTINCT id_empleado FROM servicios_cita WHERE id_cita = p_cita ORDER BY id_empleado;
    DECLARE CONTINUE HANDLER FOR NOT FOUND SET v_fin = 1;
    DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;

    SET TRANSACTION ISOLATION LEVEL READ COMMITTED;
    START TRANSACTION;
    SELECT fecha, numero_revision, estado INTO v_fecha, v_revision, v_estado FROM citas WHERE id = p_cita FOR UPDATE;
    IF v_fecha IS NULL OR v_estado <> 'confirmada' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Solo puede reprogramarse una cita confirmada.';
    END IF;
    OPEN profesionales;
    bucle: LOOP
        FETCH profesionales INTO v_empleado;
        IF v_fin = 1 THEN LEAVE bucle; END IF;
        SELECT id INTO v_bloqueo FROM empleados WHERE id = v_empleado FOR UPDATE;
    END LOOP;
    CLOSE profesionales;
    SET v_fin = 0;

    SELECT propio.id INTO v_conflicto
    FROM servicios_cita propio
    JOIN servicios_cita otro ON otro.id_empleado = propio.id_empleado AND otro.id_cita <> p_cita
    JOIN citas c ON c.id = otro.id_cita
    WHERE propio.id_cita = p_cita
      AND c.fecha = p_fecha
      AND c.estado = 'confirmada'
      AND propio.estado_servicio IN ('pendiente','en_proceso','realizado')
      AND otro.estado_servicio IN ('pendiente','en_proceso','realizado')
      AND TIME_TO_SEC(otro.hora_inicio) < TIME_TO_SEC(propio.hora_inicio) + propio.duracion_minutos * 60
      AND TIME_TO_SEC(otro.hora_inicio) + otro.duracion_minutos * 60 > TIME_TO_SEC(propio.hora_inicio)
    LIMIT 1 FOR UPDATE;
    IF v_conflicto IS NOT NULL THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'La nueva fecha produce un conflicto de horarios.';
    END IF;

    UPDATE citas SET fecha = p_fecha, numero_revision = v_revision + 1, fecha_actualizacion = NOW() WHERE id = p_cita;
    INSERT INTO historial_cita (id_cita, id_usuario_responsable, numero_revision, tipo_cambio, detalle_cambios, motivo, fecha_creacion)
    VALUES (p_cita, p_usuario, v_revision + 1, 'reprogramacion', JSON_OBJECT('fecha_anterior', v_fecha, 'fecha_nueva', p_fecha), p_motivo, NOW());
    COMMIT;
END
SQL);

        DB::unprepared(<<<'SQL'
CREATE PROCEDURE registrar_cobro_parcial(
    IN p_cita BIGINT UNSIGNED,
    IN p_metodo BIGINT UNSIGNED,
    IN p_usuario BIGINT UNSIGNED,
    IN p_importe DECIMAL(12,2),
    IN p_referencia VARCHAR(255)
)
BEGIN
    DECLARE v_cliente BIGINT UNSIGNED;
    DECLARE v_estado VARCHAR(50);
    DECLARE v_pagado DECIMAL(12,2) DEFAULT 0;
    DECLARE v_total DECIMAL(12,2) DEFAULT 0;
    DECLARE v_tasa DECIMAL(12,2);
    DECLARE v_puntos INT;
    DECLARE v_cobro BIGINT UNSIGNED;
    DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;

    START TRANSACTION;
    SELECT id_cliente, estado INTO v_cliente, v_estado FROM citas WHERE id = p_cita FOR UPDATE;
    SELECT COALESCE(SUM(co.importe), 0) INTO v_pagado
    FROM cobros co
    LEFT JOIN anulaciones_cobro ac ON ac.id_cobro = co.id
    WHERE co.id_cita = p_cita AND ac.id_cobro IS NULL
    FOR UPDATE;

    SELECT COALESCE(SUM(sc.precio_lista - sc.monto_descuento_automatico - COALESCE(dm.monto, 0)), 0) INTO v_total
    FROM servicios_cita sc
    LEFT JOIN descuentos_manuales_servicio dm ON dm.id_servicio_cita = sc.id
    WHERE sc.id_cita = p_cita AND sc.estado_servicio = 'realizado'
    FOR SHARE;

    IF v_cliente IS NULL OR v_estado <> 'completada' OR p_importe <= 0 OR v_pagado + p_importe > v_total THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'El pago excede el saldo o la cita no tiene una atencion completada.';
    END IF;
    IF NOT EXISTS (SELECT 1 FROM metodos_pago WHERE id = p_metodo AND activo = 1) THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'El metodo de pago esta inactivo.';
    END IF;

    SELECT monto_por_punto INTO v_tasa FROM configuracion_estudio WHERE id = 1 FOR SHARE;
    INSERT INTO cobros (id_cita, id_metodo_pago, id_usuario_creador, importe, referencia_pago, fecha_cobro)
    VALUES (p_cita, p_metodo, p_usuario, p_importe, p_referencia, NOW());
    SET v_cobro = LAST_INSERT_ID();

    SET v_puntos = FLOOR((v_pagado + p_importe) / v_tasa) - FLOOR(v_pagado / v_tasa);
    INSERT INTO movimientos_puntos (id_cliente, id_cobro, id_usuario_creador, tipo, puntos, fecha_creacion)
    VALUES (v_cliente, v_cobro, p_usuario, 'ganado', v_puntos, NOW());
    COMMIT;
    SELECT v_cobro AS id_cobro, v_puntos AS puntos;
END
SQL);

        DB::unprepared(<<<'SQL'
CREATE PROCEDURE anular_cobro_con_puntos(
    IN p_cobro BIGINT UNSIGNED,
    IN p_usuario BIGINT UNSIGNED,
    IN p_motivo TEXT
)
BEGIN
    DECLARE v_cita BIGINT UNSIGNED;
    DECLARE v_cliente BIGINT UNSIGNED;
    DECLARE v_anulado BIGINT UNSIGNED DEFAULT NULL;
    DECLARE v_puntos INT DEFAULT 0;
    DECLARE v_origen BIGINT UNSIGNED DEFAULT NULL;
    DECLARE v_pagado_restante DECIMAL(12,2);
    DECLARE v_tasa_actual DECIMAL(12,2);
    DECLARE v_neto INT;
    DECLARE v_ajuste INT;
    DECLARE EXIT HANDLER FOR SQLEXCEPTION BEGIN ROLLBACK; RESIGNAL; END;

    SELECT id_cita INTO v_cita FROM cobros WHERE id = p_cobro;
    START TRANSACTION;
    SELECT id_cliente INTO v_cliente FROM citas WHERE id = v_cita FOR UPDATE;
    SELECT id_cobro INTO v_anulado FROM anulaciones_cobro WHERE id_cobro = p_cobro FOR UPDATE;
    IF v_cita IS NULL OR v_anulado IS NOT NULL THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'El cobro no existe o ya fue anulado.';
    END IF;

    INSERT INTO anulaciones_cobro (id_cobro, id_usuario, motivo, fecha_creacion)
    VALUES (p_cobro, p_usuario, p_motivo, NOW());

    SELECT MAX(id), COALESCE(SUM(puntos), 0) INTO v_origen, v_puntos
    FROM movimientos_puntos
    WHERE id_cobro = p_cobro AND tipo = 'ganado';

    IF v_origen IS NOT NULL THEN
        INSERT INTO movimientos_puntos (id_cliente, id_cobro, id_usuario_creador, tipo, puntos, motivo, fecha_creacion)
        VALUES (v_cliente, p_cobro, p_usuario, 'reversion', -v_puntos, p_motivo, NOW());

        SELECT COALESCE(SUM(co.importe), 0) INTO v_pagado_restante
        FROM cobros co
        LEFT JOIN anulaciones_cobro ac ON ac.id_cobro = co.id
        WHERE co.id_cita = v_cita AND ac.id_cobro IS NULL
        FOR UPDATE;

        SELECT monto_por_punto INTO v_tasa_actual FROM configuracion_estudio WHERE id = 1 FOR SHARE;
        SELECT COALESCE(SUM(m.puntos), 0) INTO v_neto
        FROM movimientos_puntos m
        JOIN cobros co ON co.id = m.id_cobro
        WHERE co.id_cita = v_cita
        FOR SHARE;

        SET v_ajuste = FLOOR(v_pagado_restante / v_tasa_actual) - v_neto;
        IF v_ajuste <> 0 THEN
            INSERT INTO movimientos_puntos (id_cliente, id_cobro, id_usuario_creador, tipo, puntos, motivo, fecha_creacion)
            VALUES (v_cliente, p_cobro, p_usuario, 'ajuste', v_ajuste, 'Reajuste del redondeo acumulado al anular un pago parcial', NOW());
        END IF;
    END IF;
    COMMIT;
END
SQL);
    }

    public function down(): void
    {
        foreach ([
            'citas_validar_actualizacion',
            'servicios_cita_validar_insertar',
            'servicios_cita_validar_actualizar',
            'descuentos_manuales_validar_insertar',
            'descuentos_manuales_validar_actualizar',
            'historial_cita_validar_insertar',
            'cobros_con_puntos_inmutables',
            'puntos_validar_cliente',
            'movimientos_puntos_no_actualizar',
            'movimientos_puntos_no_eliminar',
            'niveles_no_eliminar_inicial',
            'asignaciones_insumos_validar_insertar',
            'asignaciones_insumos_validar_actualizar',
        ] as $trigger) {
            DB::unprepared("DROP TRIGGER IF EXISTS `{$trigger}`");
        }

        foreach ([
            'validar_horario_servicio',
            'guardar_servicio_reservado',
            'reprogramar_fecha_cita',
            'registrar_cobro_parcial',
            'anular_cobro_con_puntos',
        ] as $proc) {
            DB::unprepared("DROP PROCEDURE IF EXISTS `{$proc}`");
        }
    }
};
