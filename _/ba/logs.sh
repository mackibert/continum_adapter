#!/bin/bash

echo "========== /var/log/apache2/error_adapter.log =========="
tail -n 10 /var/log/apache2/error_adapter.log

echo ""
echo "========== /var/log/apache2/error.log =========="
tail -n 10 /var/log/apache2/error.log

echo ""
echo "========== /home/adapter/logs/stage.log =========="
tail -n 10 /home/adapter/logs/stage.log 