// file not in use since version 6.0.0
// create base db for BillRun
// this script is deprecated since version 5.25.0, please use application/controllers/Action/Dbinit.php

////Lines collection
// Add indecies to insure that theres no duplicate lines.
db.createCollection('lines');
db.lines.createIndex({'stamp': 1 }, { unique: true });
db.lines.createIndex({'urt': 1 }, { unique: false , sparse: false, background: true });
db.lines.createIndex({'type': 1 }, { unique: false , sparse: true, background: true });
db.lines.createIndex({'sid': 1, 'urt' : 1}, { unique: false , sparse: true, background: true }); // index necessary for admin panel(?)
db.lines.createIndex({'aid': 1, 'billrun': 1, 'urt' : 1}, { unique: false , sparse: false, background: true }); // rebalance index (might be useful by other processes)
db.lines.createIndex({'aid': 1, 'billrun': 1, 'type': 1, 'sid': 1}, { unique: false, sparse: false, background: true, partialFilterExpression: {'is_upfront': true}}); // BRCD-5421 - the upfront reconciliation previous cycle lines
db.lines.createIndex({'billrun': 1, 'usaget' : 1, 'type' : 1}, { unique: false , sparse: true, background: true });
db.lines.createIndex({'sid': 1 ,'session_id':1,'request_num':-1}, { unique: false, background: true });
db.lines.createIndex({'session_id':1,'request_num':-1}, { unique: false, background: true });
db.lines.createIndex({'sid': 1, 'call_reference': 1}, { unique: false, background: true });
db.lines.createIndex({'call_reference': 1, 'call_id': 1}, { unique: false, background: true });
db.lines.createIndex({'sid' : 1, 'billrun' : 1, 'urt' : 1}, { unique: false , sparse: false, background: true });

//Archive collection
//Same as lines
db.createCollection('archive');
db.archive.createIndex({'stamp': 1 }, { unique: true });
db.archive.createIndex({'urt': 1 }, { unique: false , sparse: false, background: true });
db.archive.createIndex({'type': 1 }, { unique: false , sparse: true, background: true });
db.archive.createIndex({'sid': 1, 'urt' : 1}, { unique: false , sparse: true, background: true }); // index necessary for admin panel(?)
db.archive.createIndex({'aid': 1, 'urt' : 1}, { unique: false , sparse: true, background: true }); // index necessary for admin panel(?)
db.archive.createIndex({'billrun': 1, 'usaget' : 1, 'type' : 1}, { unique: false , sparse: true, background: true });
db.archive.createIndex({'u_s': 1}, { unique: false, background: true });

//Log collection
// Add indecies to insure that theres no duplicate lines.
db.createCollection('log');
db.log.createIndex({'stamp': 1 },  { unique: true });
db.log.createIndex({'type': 1 }, { unique: false , sparse: true, background: true });
db.log.createIndex({'source': 1 }, { unique: false , sparse: false, background: true });
db.log.createIndex({'start_process_time': 1 }, { unique: false , sparse: false, background: true });
db.log.createIndex({'process_time': 1 }, { unique: false , sparse: false, background: true });
db.log.createIndex({'received_time': 1 }, { unique: false , sparse: false, background: true });
db.log.createIndex({'file_name': 1 }, { unique: false , sparse: false, background: true });
db.log.createIndex({'batch_id': 1 }, { unique: false , sparse: true, background: true });

//Audit collection
db.createCollection('audit');
db.audit.createIndex({'stamp': 1 },  { unique: true });
db.audit.createIndex({'type': 1 }, { unique: false , sparse: true, background: true });
db.audit.createIndex({'key': 1 }, { unique: false , sparse: false, background: true });
db.audit.createIndex({'collection': 1 }, { unique: false , sparse: false, background: true });
db.audit.createIndex({'urt': 1 }, { unique: false , sparse: false, background: true });
db.audit.createIndex({'user.name': 1 }, { unique: false , sparse: false, background: true });

//Rates Collection
db.createCollection('rates');
db.rates.createIndex({'key':1, 'from': 1, 'to': 1}, { unique: true, background: true });
db.rates.createIndex({'from': 1, 'to': 1 }, { unique: false , sparse: true, background: true });
db.rates.createIndex({'to': 1 }, { unique: false , sparse: true, background: true });

//Queue Collection
db.createCollection('queue');
db.queue.createIndex({'stamp': 1 }, { unique: true });
db.queue.createIndex({'calc_time': 1, 'urt': 1 }, { unique: false , background: true});//BRCD-3562 chain mode: branch-free index for the cross-stage pull and its marking update
db.queue.createIndex({'type': 1, 'calc_time': 1, 'urt': 1 }, { unique: false , background: true});//BRCD-3562 chain mode: the same pull and marking update when narrowed by --file_types
db.queue.createIndex({'aid': 1 }, { unique: false , sparse: true, background: true});
db.queue.createIndex({"hash": 1, 'calc_time':1, 'urt':1}, { unique: false , "background": true})
db.queue.createIndex({'calc_name':1, 'type': 1, 'calc_time':1, 'urt': 1  }, { unique: false , background: true });
db.queue.createIndex({'calc_name':1, 'calc_time':1, 'urt': 1  }, { unique: false , background: true });

// rebalance_queue collection
db.createCollection('rebalance_queue');
db.rebalance_queue.createIndex({"aid": 1, "billrun_key": 1}, {unique: false, "background": true})
db.rebalance_queue.createIndex({"creation_date": 1, "end_time" : 1}, {unique: false, "background": true})

//Users collection (including auth)
//Basic fields: username, password (php password_hash), roles (array of values: read, write or admin)
db.createCollection('users');
db.users.createIndex({'username': 1}, { unique: true , sparse: true, background: true });

//Billrun Collection
db.createCollection('billrun');
db.billrun.createIndex({'invoice_id': 1 }, { unique: false , sparse: true, background: true });
db.billrun.createIndex({'invoice_date': 1 }, { unique: false , sparse: true, background: true });
db.billrun.createIndex( { aid: 1,billrun_key: 1 },{ unique: true , background: true });
db.billrun.createIndex( { billrun_key: -1, 'attributes.invoicing_day': -1 },{unique: false, background: true });
db.billrun_subs.createIndex({ "aid": 1, "key": 1 });
db.billrun_grouping.createIndex({ "aid": 1, "billrun_key": 1 });

//Counters collection
db.createCollection('counters');
db.counters.createIndex({coll: 1, seq: 1}, { unique: true, sparse: false, background: true});
db.counters.createIndex({coll: 1, key: 1}, { sparse: false, background: true});

//billing_cycle Collection
// Add indecies to insure that theres no duplicate lines.
db.createCollection('billing_cycle');
db.billing_cycle.createIndex({'billrun_key': 1, 'page_number': 1, 'page_size': 1}, { unique: true , background: true });
db.billing_cycle.createIndex({'billrun_key':1, 'page_size':1,'end_time':1},{ unique: false , sparse: false, background: true });
db.billing_cycle.createIndex({'billrun_key':1, 'page_size':1,'count':1,'invoicing_day':1},{ unique: false , sparse: false, background: true });


db.createCollection('balances');
db.balances.createIndex( { aid: 1, sid: 1, from: 1, to: 1, priority: 1 },{ unique: true, background: true });
db.balances.createIndex( { aid: "hashed", sid: 1}, { background: true }); // this index for sharding
db.balances.createIndex( { sid: 1, from: 1, to: 1, priority: 1 },{ background: true});
db.balances.createIndex( { to: 1 , from: 1},{ background: true});

//Prepaid includes Collection
db.createCollection('prepaidincludes');
db.prepaidincludes.createIndex({external_id : 1}, {unique: false});
db.prepaidincludes.createIndex({name : 1}, {unique: false});
db.prepaidincludes.createIndex({from : 1, to: 1, name : 1, external_id : 1}, {unique: true});

//Prepaid groups collection
db.createCollection('prepaidgroups');
db.prepaidgroups.createIndex({ 'name':1, 'from': 1, 'to': 1 }, { unique: false, background: true });
db.prepaidgroups.createIndex({ 'name':1, 'to': 1 }, { unique: false, sparse: true, background: true });
db.prepaidgroups.createIndex({ 'description': 1}, { unique: false, background: true });

//Products groups collection
db.createCollection('product_groups');
db.product_groups.createIndex({ 'key':1, 'from': 1, 'to': 1 }, { unique: false, background: true });
db.product_groups.createIndex({ 'key':1, 'to': 1 }, { unique: false, sparse: true, background: true });
db.product_groups.createIndex({ 'description': 1}, { unique: false, background: true });

//Plans collection
db.createCollection('plans');
db.plans.createIndex({ 'name':1, 'from': 1, 'to': 1 }, { unique: false, background: true });
db.plans.createIndex({ 'name':1, 'to': 1 }, { unique: false, sparse: true, background: true });
db.plans.createIndex({ 'description': 1}, { unique: false, background: true });

//Cards
db.createCollection('cards');
db.cards.createIndex({ 'serial_number':1 }, { unique: false, background: true });
db.cards.createIndex({ 'batch_number':1, 'serial_number':1 }, { unique: true, background: true });
db.cards.createIndex({ 'secret':1 }, { unique: false, background: true });
db.cards.createIndex({ 'from':1 }, { unique: false, background: true });
db.cards.createIndex({ 'to':1 }, { unique: false, background: true });

//Subscribers
db.createCollection('subscribers');
db.subscribers.createIndex({'aid': 1 }, { unique: false, sparse: false, background: true });
db.subscribers.createIndex({'aid':1,'type':1,'from': 1 , 'to': 1}, { unique: false, sparse: false, background: true });
db.subscribers.createIndex({'invoicing_day': 1 }, { unique: false, sparse: false, background: true });
db.subscribers.createIndex({'sid': 1 }, { unique: false, sparse: true, background: true });
db.subscribers.createIndex({'from': 1 , 'to': 1}, { unique: false, sparse: true, background: true });
db.subscribers.createIndex({'to': 1 }, { unique: false, sparse: true, background: true });
db.subscribers.createIndex({'aid': "hashed", "sid":1 }, { unique: false, sparse: false, background: true }); // this index for the sharding

// Subscribers Auto Renew
db.subscribers_auto_renew_services.createIndex({'sid': 1 , 'from' : 1, 'to' : 1}, { unique: false, sparse: true, background: true });
db.subscribers_auto_renew_services.createIndex({'from': 1 , 'to': 1}, { unique: false, sparse: true, background: true });
db.subscribers_auto_renew_services.createIndex({'to': 1 }, { unique: false, sparse: true, background: true });
db.subscribers_auto_renew_services.createIndex({'next_renew_date': 1 }, { unique: false, sparse: true, background: true });

//Statistics
db.statistics.createIndex({'creation_date': 1}, {unique: false, sparse: true, background: true});

db.createCollection('services');
db.services.createIndex({'name':1, 'from': 1, 'to': 1}, { unique: true, background: true });
db.services.createIndex({name : 1}, {unique: false});
db.services.createIndex({ 'description': 1}, { unique: false, background: true });

//Config Collection
db.createCollection('config', {capped: true, size:104857600});
db.config.createIndex({ 'urt': -1 }, { unique: false, background: true });

db.createCollection('events');
db.createCollection('event_settings');
db.event_settings.createIndex({ 'key': 1 }, { unique: true, background: true });
db.event_settings.createIndex({ 'type': 1, 'from': 1, 'to': 1 }, { background: true });
db.createCollection('carriers');

//Collections Steps
db.createCollection('collection_steps');
db.collection_steps.createIndex({'trigger_date': 1 }, { unique: false , sparse: true, background: true });
db.collection_steps.createIndex({'extra_params.aid': 1 }, { unique: false , sparse: true, background: true });

db.createCollection('bills');
db.bills.createIndex({'aid': "hashed" }, { unique: false , background: true});
db.bills.createIndex({'txid': 1 }, { unique: false , sparse: true, background: true});
db.bills.createIndex({'invoice_id': 1 }, { unique: false, background: true});
db.bills.createIndex({'billrun_key': 1 }, { unique: false, background: true});
db.bills.createIndex({'invoice_date': 1 }, { unique: false, background: true});
db.bills.createIndex({'urt': 1 }, { unique: false, background: true});
db.bills.createIndex({'left': 1 }, { unique: false, sparse: true, background: true });
db.bills.createIndex({'left_to_pay': 1 }, { unique: false, sparse: true, background: true });
db.bills.createIndex({'log_stamp': 1 }, { unique: false, sparse: true, background: true });
db.bills.createIndex({'batch_id': 1 }, { unique: false, sparse: true, background: true });

//Discounts Collection
db.createCollection('discounts');
db.discounts.createIndex({'key':1, 'from': 1}, { unique: true, background: true });
db.discounts.createIndex({'from': 1, 'to': 1 }, { unique: false , sparse: true, background: true });
db.discounts.createIndex({'to': 1 }, { unique: false , sparse: true, background: true });

//Operations Collection
db.createCollection('operations');

//Reports Collection
db.createCollection('reports');

// Events collection
db.events.createIndex({'creation_time': 1 }, { unique: false , sparse: true, background: true });
db.events.ensureIndex({'notify_time': 1 , 'start_notify_time': 1}, { unique: false , sparse: false, background: true });

// Auto Renew Collection
db.createCollection('autorenew');
db.autorenew.createIndex({ 'from': 1, 'to': 1, 'next_renew': 1}, { unique: false , sparse: true, background: true });
db.autorenew.createIndex({ 'sid': 1, 'aid': 1}, { unique: false, sparse: true, background: true });

//operations
db.operations.createIndex({action:1,filtration:1,start_time:1,end_time:1},{ background: true });
db.operations.createIndex({action:1,end_time:1},{ background: true });
db.operations.createIndex({ 'action': 1, 'filtration': 1, 'lock_end_time': 1, 'lock_expiry_time': 1 }, { background: true });
db.operations.createIndex({ 'lock_start_time': 1 }, { expireAfterSeconds: 5256000 });
db.operations.createIndex({ 'start_time': 1 }, { expireAfterSeconds: 5256000 });

// Taxes Collection
db.createCollection('taxes');
db.taxes.createIndex({'key':1, 'from': 1, 'to': 1}, { unique: true, background: true });
db.taxes.createIndex({'from': 1, 'to': 1 }, { unique: false , sparse: true, background: true });
db.taxes.createIndex({'to': 1 }, { unique: false , sparse: true, background: true });

//Charges Collection
db.createCollection('charges');
db.charges.createIndex({'key':1, 'from': 1}, { unique: true, background: true });
db.charges.createIndex({'from': 1, 'to': 1 }, { unique: false , sparse: true, background: true });
db.charges.createIndex({'to': 1 }, { unique: false , sparse: true, background: true });

//Suggestions Collection
db.createCollection('suggestions');
db.suggestions.createIndex({'aid': 1, 'sid': 1, 'billrun_key': 1, 'status': 1, 'key':1, 'recalculation_type':1, 'estimated_billrun':1}, { unique: false , background: true});
db.suggestions.createIndex({'status': 1 }, { unique: false , background: true});

//BRCD-2855 Oauth support
db.createCollection("oauth_clients");
db.createCollection("oauth_access_tokens");
db.createCollection("oauth_authorization_codes");
db.createCollection("oauth_refresh_tokens");
db.createCollection("oauth_users");
db.createCollection("oauth_scopes");
db.createCollection("oauth_jwt");

db.oauth_clients.createIndex({'client_id': 1 });
db.oauth_access_tokens.createIndex({'access_token': 1 });
db.oauth_authorization_codes.createIndex({'authorization_code': 1 });
db.oauth_refresh_tokens.createIndex({'refresh_token': 1 });
db.oauth_users.createIndex({'username': 1 });
db.oauth_scopes.createIndex({'oauth_scopes': 1 });

//webhooks collection
db.createCollection('webhooks');
db.webhooks.createIndex({'webhook_id': 1}, { unique: true , background: true});
db.webhooks.createIndex({'module' : 1, 'action' : 1 }, { unique: false , background: true});

db.createCollection('jobs_messages');
db.createCollection('jobs_queues');
db.jobs_messages.createIndex({'created': 1}, { 'unique': false, 'background': true, 'expireAfterSeconds': 16070400 });
db.jobs_messages.createIndex({'start_time': 1}, { 'unique': false, 'background': true });
db.jobs_messages.createIndex({'timeout': 1}, { 'unique': false, 'background': true });
db.jobs_messages.createIndex({'complete_time': 1}, { 'unique': false, 'background': true });
db.jobs_messages.createIndex({'schedule': 1}, { 'unique': false, 'background': true });
db.jobs_messages.createIndex({'handle': 1}, { 'unique': false, 'background': true });
db.jobs_messages.createIndex({'md5': 1}, { 'unique': true, 'background': true });
db.jobs_messages.createIndex({'queue_name': 1, 'done': 1, 'schedule': 1, 'timeout': 1 }, { 'unique': false, 'background': true });
db.jobs_messages.createIndex({'body.parent': 1, }, { 'unique': false, 'background': true });
db.jobs_messages.createIndex({'body.type': 1, 'created': -1}, { 'unique': false, 'background': true });
