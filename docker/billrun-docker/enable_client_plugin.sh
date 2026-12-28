#!/bin/bash

if test -d "/plugin/application/"; then
if test -d "/plugin/application/plugins/"; then
     cd /plugin/application/plugins/
     for f in *.php
     do
          rm -f "/billrun/application/plugins/"$f
          ln -s /plugin/application/plugins/$f "/billrun/application/plugins/"$f
     done
     for f in /plugin/application/plugins/*.json
     do
          [ -f "$f" ] || break
          echo -e "\nconfiguration.include[] = $f" >> /billrun/conf/container.ini
     done
     fi
     for f in /plugin/conf/*.json
     do
          [ -f "$f" ] || break
          echo -e "\nconfiguration.include[] = $f" >> /billrun/conf/container.ini
     done
fi

if test -d "/plugin/application/controllers/Action/"; then
     cd /plugin/application/controllers/Action/
     for f in *.php
     do
          rm -f "/billrun/application/controllers/Action/"$f
          ln -s /plugin/application/controllers/Action/$f "/billrun/application/controllers/Action/"$f
     done
fi

if test -d "/plugin/application/views/"; then
     cd /plugin/application/views/
     for d in *
     do
          rm -rf "/billrun/application/views/"$d
          ln -s /plugin/application/views/$d "/billrun/application/views/"$d
     done
fi

if test -d "/plugin/library/Billrun/PaymentGateway/"; then
cd /plugin/library/Billrun/PaymentGateway/
     for f in *.php
     do
          rm -f "/billrun/library/Billrun/PaymentGateway/"$f
          ln -s /plugin/library/Billrun/PaymentGateway/$f "/billrun/library/Billrun/PaymentGateway/"$f
     done
fi

if test -d "/plugin/conf/translations/overrides/"; then
    unlink /billrun/conf/translations/overrides
    mkdir -p /billrun/conf/translations/
    ln -s /plugin/conf/translations/overrides /billrun/conf/translations/overrides
fi 

if test -d "/plugin/tests/"; then
cd /plugin/tests/
for f in {acceptance,all,api,functional,unit,bc}/plugin/*
do
    if test -e $f; then
         if ! test -e /billrun/tests/$f; then
            mkdir -p /billrun/tests/$(dirname "$f")
            ln -s /plugin/tests/$f /billrun/tests/$f
         fi
    fi
done
fi

if test -d "/plugin/conf/exporter/"; then
 cd /plugin/conf/exporter/
 mkdir -p "/billrun/conf/exporter/"
     for f in *.ini
     do
          rm -f "/billrun/conf/exporter/"$f
          ln -s /plugin/conf/exporter/$f "/billrun/conf/exporter/"$f
     done
fi 


if test -d "/plugin/docker/billrun-docker/mockup-servers/crm_data/plugins/"; then
     cd /plugin/docker/billrun-docker/mockup-servers/crm_data/plugins/
     mkdir -p "/billrun/docker/billrun-docker/mockup-servers/crm_data/plugins/"
     for d in *
     do
          rm -rf "/billrun/docker/billrun-docker/mockup-servers/crm_data/plugins/"$d
          ln -s /plugin/docker/billrun-docker/mockup-servers/crm_data/plugins/$d "/billrun/docker/billrun-docker/mockup-servers/crm_data/plugins/"$d
     done
fi

if test -d "/plugin/conf/PaymentGateways/"; then
     cd /plugin/conf/PaymentGateways/
     for xsd_src in */*/*/xsd/*.xsd
     do
          [ -f "$xsd_src" ] || continue
          mkdir -p "/billrun/conf/PaymentGateways/$(dirname "$xsd_src")"
          rm -f "/billrun/conf/PaymentGateways/$xsd_src"
          ln -s "/plugin/conf/PaymentGateways/$xsd_src" "/billrun/conf/PaymentGateways/$xsd_src"
     done
fi

if test -d "/plugin/application/migrations/"; then
     cd /plugin/application/migrations/
     mkdir -p "/billrun/application/migrations/plugins/"
     for f in *.php
     do
          rm -f "/billrun/application/migrations/plugins/"$f
          ln -s /plugin/application/migrations/$f "/billrun/application/migrations/plugins/"$f
     done
fi

cd /billrun

exec "$@"
