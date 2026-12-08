// file not in use since version 6.0.0
// script to enable sharding on the billing collections
// if you're updating this file please also update script.js -> sharding/mongos section
var _dbName = db.getName();
print('running sharding on db: ' + _dbName);
sh.enableSharding(_dbName);
sh.shardCollection(_dbName + ".lines",  { "stamp" : 1 } );
sh.shardCollection(_dbName + ".archive",  { "stamp" : 1 } );
sh.shardCollection(_dbName + ".rates", { "key" : 1 } );
sh.shardCollection(_dbName + ".billrun", {"aid": "hashed", "billrun_key": 1});
sh.shardCollection(_dbName + ".balances", {"aid": "hashed", sid: 1});
sh.shardCollection(_dbName + ".audit",  { "stamp" : 1 } );
sh.shardCollection(_dbName + ".queue", { "stamp" : 1 } );
sh.shardCollection(_dbName + ".billrun_subs", { "aid" : 1, "key" : 1 } );
sh.shardCollection(_dbName + ".billrun_grouping", { "aid" : 1, "billrun_key" : 1 } );
if (Number(db.version().charAt(0)) >= 6) {
    sh.shardCollection(_dbName + ".bills", {"aid": "hashed"});
}
if (db.version() >= "8") {
	sh.shardCollection(_dbName + ".jobs_messages", { "md5" : 1 } );
}
if (db.version() >= "8") {
	sh.shardCollection(_dbName + ".jobs_messages", { "md5" : 1 } );
}
//sh.shardCollection(_dbName + ".events", { "stamp" : 1 } );
sh.shardCollection(_dbName + ".subscribers", { "aid" : "hashed", "sid": 1});
//sh.shardCollection(_dbName + ".cards", { "batch_number":1, "serial_number":1 } );
//sh.shardCollection(_dbName + ".plans", { "name" : 1 } );
