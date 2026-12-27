#!/bin/sh
# Envoie les commandes en attente à Sanadokom, avec les réessais d'order.php.
while :; do php /var/www/html/order.php --sync || true; sleep 10; done
