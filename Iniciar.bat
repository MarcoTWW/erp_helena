@echo off
echo Iniciando o servidor local e abrindo o sistema...
title Servidor ERP - Cabeleireira
start /B php.exe -S localhost:8080 -t %~dp0
timeout /t 2 >nul
start http://localhost:8080
echo Servidor rodando. Pressione qualquer tecla para para-lo.
pause >nul
taskkill /F /IM php.exe >nul 2>&1