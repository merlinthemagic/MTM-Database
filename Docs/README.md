### What is this?

A wrapper for working with mysql PDO

#### Get an adaptor for MySql
```
$dbObj		= \MTM\Database\Factories::getMySQL()->getConnection("IpAddress", "username", "password");
```

#### Get a connection to a specific database:
```
//The conncetion can access any database when selecting, 
//you are simply specifying the default when doing insert, update
$connObj		= $dbObj->getNewClient("MyDatabase");
```

#### Select multiple rows with constraints:
```
$sql	= "SELECT mt.* FROM `myTable` mt
			WHERE mt.first LIKE :fname
			AND mt.last=:last
			";
$qPs	= array(":fname" => "%somename%", ":last" => "jackson");
$rows	= $connObj->getAll($sql, $qPs);
if ($rows !== null) {
	foreach ($rows as $row) {
		//something
	}
}

```
#### Select multiple rows with no constraints:
```
$sql	= "SELECT mt.* FROM `myTable` mt
			";
$rows	= $connObj->getAll($sql);
if ($rows !== null) {
	foreach ($rows as $row) {
		//something
	}
}

```

#### Select single row with constraints:
```
$sql	= "SELECT mt.* FROM `myTable` mt
			WHERE mt.first=:fname
			AND mt.last=:last
			";
$qPs	= array(":fname" => "jack", ":last" => "jackson");
$row	= $connObj->getRow($sql, $qPs);
if ($row !== null) {
	//something
}

```

#### Select single cell with constraints:
```
$sql	= "SELECT mt.age FROM `myTable` mt
			WHERE mt.first=:fname
			AND mt.last=:last
			";
$qPs	= array(":fname" => "jack", ":last" => "jackson");
$cell	= $connObj->getCell($sql, $qPs);
if ($cell !== null) {
	//something
}

```

#### Insert single record
```
$data					= array();
$data["fname"]		= "Lois";
$data["lname"]		= "Clarke";
$id						= $connObj->insert("myTable", $data); //returns primary key for the new record
```
#### Insert multiple record
```
$datas					= array();

//record one
$data					= array();
$data["fname"]		= "Troy";
$data["lname"]		= "Plamo";
$datas[]				= $data;

//record two
$data					= array();
$data["fname"]		= "Peter";
$data["lname"]		= "Lada";
$datas[]				= $data;

$connObj->insert("myTable", $datas);
```

#### Update with constraints:
```
$data					= array();
$data["fname"]		= "Lois";
$data["lname"]		= "Clarke";

$where					= "id=:myId";
$qPs					= array(":myId" => 5);
$connObj->update("myTable", $data, $where, $qPs);
```
#### Update with no constraints:
```
$data					= array();
$data["fname"]		= "Lois";
$data["lname"]		= "Clarke";

$connObj->update("myTable", $data);

```

#### Split reads and writes between a master and a replica:
```
$dbObj		= \MTM\Database\Factories::getMySQL()->getConnection("MasterIp", "username", "password");

//all writes go to the master, reads go to the replica once it has caught up to our last write
//the replica has its own username, password and port (default 3306), nothing is taken from the master
$dbObj->setReplica("ReplicaIp", "username", "password");
$connObj	= $dbObj->getNewClient("MyDatabase");

$connObj->insert("myTable", $data);		//master
$connObj->getRow($sql, $qPs);			//master, until the replica has the insert, then replica
```
After every write the lib asks the master for the GTIDs it has executed since the connection made its first write (the token).
Before a read the replica connection is asked if it has all of them (`GTID_SUBSET`). If not the read goes to the master, a read never waits for the replica.
The master must run with `gtid_mode=ON`. Without GTIDs every read goes to the master.

Things to know:

- `getAll()`, `getRow()` and `getCell()` go to the replica for `SELECT`, `SHOW`, `DESCRIBE`, `EXPLAIN` and `WITH ... SELECT`. Any other statement is a write and goes to the master.
- Locking reads (`FOR UPDATE`, `FOR SHARE`), reads that use `@variables`, `LAST_INSERT_ID()`, `FOUND_ROWS()` or the lock functions go to the master.
- After `START TRANSACTION` / `BEGIN` every read from that client goes to the master until `COMMIT` / `ROLLBACK`.
- Temporary tables, `USE` and `SET` only exist on the master connection. Pin a client that depends on them: `$connObj->setMasterOnly(true);`
- If the replica cannot be reached, or fails a read, the master serves the read.

#### Get told when the replica falls behind:
```
//called with ($dbObj, $infoObj). $infoObj->state is one of:
//replicaBehind: 	has not caught up to our writes for 30 sec, repeats every 30 sec. Reads stay on the master
//replicaRecovered: caught up again
//replicaDown: 		cannot connect
//replicaUp: 		connected again
//masterBehind: 	after a failover the new master does not have our earlier writes
//gtidUnavailable: 	the master does not have gtid_mode=ON
$dbObj->setReplicaCb($myObj, "myMethod");

//without a callback the problems are written to the PHP error log

//alarm after, check interval once behind, reconnect interval, connect timeout, wait for a new master. All in seconds
$dbObj->setReplicaTiming(30, 1, 5, 5, 3);

//counters, the current token and how long it has been pending
$statusObj	= $dbObj->getReplicaStatus();

//a token that can never verify (e.g. a transaction that will never reach the replica) keeps all reads on the master
//once the cause is understood this sends them back to the replica
$dbObj->clearWriteToken();
```

#### Connect with certificates:
```
//CA to verify the server, client certificate + key to authenticate (accounts created with REQUIRE X509)
$dbObj->setSsl("/path/ca.pem", "/path/client-cert.pem", "/path/client-key.pem");

//only verify the server
$dbObj->setSsl("/path/ca.pem");

//dont check the server certificate against the hostname / CA
$dbObj->setSsl("/path/ca.pem", "/path/client-cert.pem", "/path/client-key.pem", false);

//the replica is set on its own, same arguments. Without this call the replica connection uses no certificates
$dbObj->setReplicaSsl("/path/replica-ca.pem", "/path/replica-client-cert.pem", "/path/replica-client-key.pem");
```
`setSsl()` only applies to the master and `setReplicaSsl()` only to the replica, so either one can use certificates without the other.
Set the certificates before the first query, open connections keep their settings until they reconnect.
