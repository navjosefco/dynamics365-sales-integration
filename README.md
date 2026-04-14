# Integración POS a Dynamics 365 Business Central (API REST / PHP)

Este proyecto es un servicio de sincronización automatizada construido en PHP que extrae los datos de ventas diarias de un sistema de Punto de Venta (POS) basado en MySQL, formatea la información contable y la envía directamente al ERP **Microsoft Dynamics 365 Business Central** a través de su API REST (OData V4).

##  Retos Técnicos Resueltos

### 1. El Problema del Redondeo (Penny-Rounding Issue)
Los sistemas ERP calculan los impuestos línea por línea, mientras que los sistemas POS suelen calcular sobre el subtotal. Esto genera descuadres matemáticos de **±0.01€** que impiden el registro del asiento contable en Business Central.
- **Solución:** Implementación de una lógica matemática de ajuste dinámico (compensación neta inversa) en la última línea del payload JSON para forzar el cuadre perfecto entre el origen (SQL) y el destino (BC) sin generar líneas de error.

### 2. Autenticación Segura (OAuth 2.0)
Gestión completa del flujo de autenticación con **Azure Active Directory (Entra ID)** mediante el flujo `client_credentials` para una comunicación segura y desatendida servidor-a-servidor.

### 3. Auditoría y Trazabilidad
El script no solo envía la información de forma unidireccional, sino que está preparado para validar las respuestas HTTP de Microsoft y auditar que los totales registrados coinciden exactamente con la base de datos origen.

##  Stack Tecnológico
- **Lenguaje:** PHP 8.x
- **Bases de Datos:** MySQL / MariaDB
- **Integraciones:** API REST, OData V4, Microsoft Graph (OAuth2)
- **Librerías:** cURL, ext-json

##  Requisitos Previos
Para ejecutar este script en un entorno local o de producción, necesitas:
- **PHP 8.0** o superior.
- Extensión **cURL** habilitada en tu archivo `php.ini`.
- Extensión **JSON** y **PDO/MySQLi** habilitadas.
- Credenciales válidas de una aplicación registrada en Azure Active Directory con permisos sobre Business Central.

