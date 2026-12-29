<?php

require_once __DIR__ . '/../AutenticacionMovil.php';

function caIdentidadAutorizada(PDO $Conexion): array
{
    try {

        $sesion = movilRequerirPermiso(
            $Conexion,
            'MANIOBRAS'
        );

        return [
            'IdUsuario' => $sesion['IdUsuario'],
            'IdDispositivo' => $sesion['IdDispositivo'],
            'IdUbicacion' => $sesion['IdUbicacion'],
            'Guardia' => $sesion['Descripcion'] ?: $sesion['Usuario'],
            'PuedeManiobras' => true
        ];

    } catch (MovilAuthError $e) {

        throw new CAError(
            $e->status,
            $e->getMessage()
        );

    }
}