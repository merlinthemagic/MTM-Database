<?php
//© 2026 Martin Peter Madsen
namespace MTM\Database\Models\Mysql\Server;

abstract class Replication extends Methods
{
	//Everything needed to split reads and writes between a master and a replica, and to connect with certificates.
	//Nothing in Alpha.php or Methods.php knows about this class. It sits on top of Methods and takes over:
	//getAdaptor():			decides which connection a query in Methods.php gets, and makes the connections
	//getAll() / getRow():	routed to the replica or the master, then handed to the method in Methods.php
	//insert() / update() / delete(): handed to the method in Methods.php, with the token fetched after
	//exceptionHandler():	sees the original exception before Methods.php rewrites it
	//terminateClient():	also closes the replica connection, and keeps the writes of the client in the token
	//
	//Each client has one connection to the master and, when a replica is set, one to the replica.
	//All writes go to the master. Reads go to the replica, but only once that replica has executed
	//every transaction the master had executed at the time of our last write (read your writes).
	//
	//That point in time is kept as a GTID set, the token:
	//baseline:	the gtid_executed of the master, taken on a master connection right before its first write
	//token:	gtid_executed of the master minus the baseline, fetched after every write. It is cumulative,
	//			so the latest token covers every earlier write. Tokens are never thrown away by the lib,
	//			a replica we connect to tomorrow can be further behind than the one we use today
	//verified:	a connection is verified when it has been shown to contain the current token, tracked by
	//			comparing the token version stored on the connection to $_gtidVer
	
	protected $_sslObj=null;
	
	//optional replica that serves the reads. Nothing is inherited from the master, the replica has its own settings
	protected $_repHostname=null;
	protected $_repUsername=null;
	protected $_repPassword=null;
	protected $_repPort=3306;
	protected $_repSslObj=null;
	protected $_repObjs=array(); //replica connections by client guid

	protected $_gtidOk=true; //false: master has no usable GTIDs, every read goes to the master
	protected $_gtidCarry=""; //tokens from master connections that have closed
	protected $_gtidCarryCount=0;
	protected $_gtidLost=array(); //baselines of master connections that were lost during a write, token unknown
	protected $_gtidToken=""; //the carry + the token of every open master connection
	protected $_gtidVer=0; //changes every time the token does
	protected $_gtidPendingSince=null; //when the replica first failed to verify
	protected $_gtidAlarmLast=null;

	protected $_repCb=null;
	protected $_repDown=false;
	protected $_repRetryAt=0;
	protected $_repConnTimeout=5;
	protected $_repRetrySecs=5;
	protected $_repCheckSecs=1;
	protected $_repAlarmSecs=30;
	protected $_masterWaitSecs=3;
	protected $_masterOnly=array(); //client guids that never read from the replica
	protected $_routeObj=null; //replica connection the query in progress must use
	protected $_rawEx=null; //first exception of the query in progress, before it was rewritten
	protected $_repStats=array("replicaReads" => 0, "masterReads" => 0, "checks" => 0, "checksFailed" => 0);

	//settings
	public function setSsl($caPath=null, $certPath=null, $keyPath=null, $verifyServer=true)
	{
		//$caPath: CA certificate used to verify the server
		//$certPath + $keyPath: client certificate and private key, for accounts that REQUIRE X509 / SUBJECT / ISSUER
		//the account password is still sent, use an empty string if the account has none
		//call with no arguments to go back to a connection without certificates
		//connections that are already open keep their settings until they reconnect
		//applies to the master only, the replica has setReplicaSsl()
		$this->_sslObj		= $this->getSslObj($caPath, $certPath, $keyPath, $verifyServer);
		return $this;
	}
	public function setReplica($hostname, $username=null, $password=null, $port=3306)
	{
		//reads go to the replica once it has caught up to the last write this process made, all writes go to the master
		//$hostname === null removes the replica, everything goes to the master
		if ($hostname !== null) {
			$this->isStrMax($hostname, 255, true);
			$this->isStr($username, true);
			$this->isStr($password, true);
			$this->isint($port, true);
		} else {
			$username	= null;
			$password	= null;
			$port		= 3306;
		}
		$this->_repHostname	= $hostname;
		$this->_repUsername	= $username;
		$this->_repPassword	= $password;
		$this->_repPort		= $port;
		$this->replicaChanged();
		return $this;
	}
	public function setReplicaSsl($caPath=null, $certPath=null, $keyPath=null, $verifyServer=true)
	{
		//same as setSsl(), for the replica connection
		//call with no arguments to go back to a connection without certificates
		$this->_repSslObj	= $this->getSslObj($caPath, $certPath, $keyPath, $verifyServer);
		return $this;
	}
	public function hasReplica()
	{
		return ($this->_repHostname !== null);
	}
	public function getReplicaHostname()
	{
		return $this->_repHostname;
	}
	public function setMasterOnly($connObj, $bool)
	{
		//true: every read from this client goes to the master
		//use it for work that depends on the session of the master: temporary tables, locks, stored routines that write
		if ($bool === true) {
			$this->_masterOnly[$connObj->getGuid()]	= true;
		} else {
			unset($this->_masterOnly[$connObj->getGuid()]);
		}
		return $this;
	}
	protected function getSslObj($caPath, $certPath, $keyPath, $verifyServer)
	{
		if ($caPath === null && $certPath === null && $keyPath === null) {
			return null;
		} elseif (($certPath === null) !== ($keyPath === null)) {
			throw new \Exception("Client certificate and key must be set together", 18794);
		} elseif (is_bool($verifyServer) === false) {
			throw new \Exception("Invalid server verification input", 18795);
		}
		foreach (array($caPath, $certPath, $keyPath) as $path) {
			if ($path !== null && (is_string($path) === false || is_readable($path) === false)) {
				throw new \Exception("Certificate file is not readable", 18796);
			}
		}
		$rObj				= new \stdClass();
		$rObj->ca			= $caPath;
		$rObj->cert			= $certPath;
		$rObj->key			= $keyPath;
		$rObj->verify		= $verifyServer;
		return $rObj;
	}
	public function setReplicaCb($obj, $method)
	{
		//called with ($serverObj, $infoObj) when the replica falls behind, recovers or cannot be reached,
		//see notify() for the states. Without a callback problems are written to the error log
		if ($obj === null && $method === null) {
			$this->_repCb		= null;
		} elseif (is_object($obj) === false) {
			throw new \Exception("Invalid input, object expected", 19847);
		} elseif (is_string($method) === false) {
			throw new \Exception("Invalid input, string expected", 19848);
		} elseif (method_exists($obj, $method) === false) {
			throw new \Exception("Invalid input, object does not contain method", 19849);
		} else {
			$this->_repCb		= array($obj, $method);
		}
		
		return $this;
	}
	public function setReplicaTiming($alarmSecs=30, $checkSecs=1, $retrySecs=5, $connTimeout=5, $masterWaitSecs=3)
	{
		//$alarmSecs: 		replica has not caught up to our writes for this long, raise the alarm (and repeat it at this interval)
		//$checkSecs: 		once the replica has been behind for this long, only test it this often, not on every read
		//$retrySecs: 		replica cannot be reached, wait this long before trying to connect again
		//$connTimeout: 	connect timeout for the replica, keep it short, the master serves the reads while we wait
		//$masterWaitSecs:	a master connection that does not have our earlier writes (failover, other primary) gets this long to apply them
		foreach (func_get_args() as $secs) {
			if (is_numeric($secs) === false || $secs < 0) {
				throw new \Exception("Invalid timing input", 18797);
			}
		}
		$this->_repAlarmSecs	= $alarmSecs;
		$this->_repCheckSecs	= $checkSecs;
		$this->_repRetrySecs	= $retrySecs;
		$this->_repConnTimeout	= $connTimeout;
		$this->_masterWaitSecs	= $masterWaitSecs;
		return $this;
	}
	public function getReplicaStatus()
	{
		$rObj					= new \stdClass();
		$rObj->enabled			= $this->hasReplica();
		$rObj->gtidUsable		= $this->_gtidOk;
		$rObj->token			= $this->_gtidToken;
		$rObj->tokenUnknown		= (count($this->_gtidLost) > 0);
		$rObj->replicaDown		= $this->_repDown;
		$rObj->pendingSecs		= null;
		if ($this->_gtidPendingSince !== null) {
			$rObj->pendingSecs	= round(microtime(true) - $this->_gtidPendingSince, 3);
		}
		foreach ($this->_repStats as $key => $val) {
			$rObj->$key			= $val;
		}
		return $rObj;
	}
	public function clearWriteToken()
	{
		//forget every write made so far, reads go straight back to the replica
		//the lib never does this on its own. It is the way out when a token can never verify,
		//e.g. a transaction that exists on a master but will never reach the replica
		$this->_gtidCarry			= "";
		$this->_gtidCarryCount		= 0;
		$this->_gtidLost			= array();
		$this->_gtidOk				= true;
		$this->_gtidPendingSince	= null;
		$this->_gtidAlarmLast		= null;
		foreach ($this->_adapObjs as $adapObj) {
			$adapObj->baseline		= null;
			$adapObj->token			= "";
		}
		$this->_gtidVer++;
		$this->setToken();
		return $this;
	}
	protected function replicaChanged()
	{
		foreach (array_keys($this->_repObjs) as $guid) {
			$this->closeAdaptor($this->dropReplica($guid));
		}
		$this->_repRetryAt			= 0;
		$this->_repDown				= false;
		$this->_gtidOk				= true;
		$this->_gtidPendingSince	= null;
		$this->_gtidAlarmLast		= null;
	}

	//connections
	protected function newPdo($dsn, $username, $password, $opts)
	{
		return new \PDO($dsn, $username, $password, $opts);
	}
	protected function getPdoAttr($name)
	{
		//PHP 8.4 moved the driver constants to Pdo\Mysql and 8.5 deprecated the old ones
		if (defined("Pdo\\Mysql::ATTR_" . $name) === true) {
			return constant("Pdo\\Mysql::ATTR_" . $name);
		} else {
			return constant("PDO::MYSQL_ATTR_" . $name);
		}
	}
	protected function newAdaptor($connObj, $role)
	{
		if ($connObj->getDatabaseName() === null) {
			throw new \Exception("Default database name must be set", 1111);
		}
		$host		= $this->_hostname;
		$port		= $this->_dbPort;
		$user		= $this->_dbUsername;
		$pass		= $this->_dbPassword;
		$sslObj		= $this->_sslObj;
		$timeout	= $this->_connTimeout;
		if ($role == "replica") {
			$host		= $this->_repHostname;
			$port		= $this->_repPort;
			$user		= $this->_repUsername;
			$pass		= $this->_repPassword;
			$sslObj		= $this->_repSslObj;
			$timeout	= min($this->_connTimeout, $this->_repConnTimeout);
		}

		//Install PDO classes on CentOS: yum install php-mysqlnd --enablerepo=remi,epel
		//stop from raising errors, throw exceptions in stead
		$opts = array(
				\PDO::ATTR_ERRMODE	 				=> \PDO::ERRMODE_EXCEPTION,
				\PDO::ATTR_TIMEOUT					=> $timeout,
				\PDO::ATTR_EMULATE_PREPARES		 	=> false
		);
		if ($sslObj !== null) {
			if ($sslObj->ca !== null) {
				$opts[$this->getPdoAttr("SSL_CA")]		= $sslObj->ca;
			}
			if ($sslObj->cert !== null) {
				$opts[$this->getPdoAttr("SSL_CERT")]	= $sslObj->cert;
				$opts[$this->getPdoAttr("SSL_KEY")]		= $sslObj->key;
			}
			$opts[$this->getPdoAttr("SSL_VERIFY_SERVER_CERT")]	= $sslObj->verify;
		}

		try {
			$adaptor 			= $this->newPdo("mysql:host=".$host.":".$port.";dbname=".$connObj->getDatabaseName(), $user, $pass, $opts);
		} catch (\Exception $e) {
			if ($e->getCode() == 2002 && strpos(strtolower($e->getMessage()), "getaddrinfo failed") !== false) {
				//DNS resolution error
				throw new \Exception("Cannot resolve database host: " . $host);
			}
			throw $e;
		}

		$adapObj				= new \stdClass();
		$adapObj->role			= $role;
		$adapObj->hostname		= $host;
		$adapObj->init			= time();
		$adapObj->last			= time();
		$adapObj->trans			= time();
		$adapObj->adaptor		= $adaptor;
		$adapObj->maxWait		= 28800;
		$adapObj->maxPacket		= 1048576;
		$adapObj->maxPrepCount	= 16382;

		$adapObj->inTrans		= false; //transaction opened with a raw statement
		$adapObj->baseline		= null; //master only
		$adapObj->token			= ""; //master only
		$adapObj->verVer		= null; //token version this connection is known to contain
		$adapObj->lastCheck		= 0; //replica only
		if ($role == "master" && $this->_gtidToken === "" && count($this->_gtidLost) == 0) {
			//nothing written yet, nothing it can be missing
			$adapObj->verVer	= $this->_gtidVer;
		}

		//test renewing the adaptor
		//     				$adapObj->adaptor->query("SET SESSION wait_timeout = 3");

		$query		= "SHOW SESSION VARIABLES LIKE \"wait_timeout\"";
		$stmt		= $adapObj->adaptor->prepare($query);
		$stmt->execute();
		$row		= $stmt->fetch(\PDO::FETCH_ASSOC);
		if ($row !== false) {
			$adapObj->maxWait		= intval($row["Value"]);
		}
		if ($role == "master") {
			//only needed for inserts
			$query		= "SHOW SESSION VARIABLES LIKE \"max_allowed_packet\"";
			$stmt		= $adapObj->adaptor->prepare($query);
			$stmt->execute();
			$row		= $stmt->fetch(\PDO::FETCH_ASSOC);
			if ($row !== false) {
				$adapObj->maxPacket		= intval($row["Value"]);
			}

			$query		= "SELECT @@max_prepared_stmt_count AS Count";
			$stmt		= $adapObj->adaptor->prepare($query);
			$stmt->execute();
			$row		= $stmt->fetch(\PDO::FETCH_ASSOC);
			if ($row !== false) {
				$adapObj->maxPrepCount	= intval($row["Count"]);
			}
		}
		return $adapObj;
	}
	protected function isAlive($adapObj)
	{
		//our last request was a long time ago, the connection may have timed out
		$alive					= true;
		$this->_waitTimeoutErr	= false;
		set_error_handler(array($this, "waitTimeoutHandler"));
		try {
			@$adapObj->adaptor->query("SELECT 1");
		} catch (\Exception $e) {
			//catch timeout errors: SQLSTATE[HY000]: General error: 2006 MySQL server has gone away HY000
			$alive				= false;
		}
		restore_error_handler();
		if ($this->_waitTimeoutErr === true) {
			//sometimes a timeout error does not result in an exception
			//rather we get a packet out of order warning
			//PHP Warning:  Packets out of order. Expected 1 received 0. Packet size=145
			$this->_waitTimeoutErr	= false;
			$alive					= false;
		}
		return $alive;
	}
	protected function isConnLost($e)
	{
		if (in_array((string) $e->getCode(), array("2002", "2006", "2013", "08S01", "18790", "18791", "18793"), true) === true) {
			return true;
		}
		return (preg_match("/gone away|lost connection|shutdown in progress|broken pipe|connection (refused|reset|timed out)|error (reading|writing|while sending)/i", $e->getMessage()) == 1);
	}
	protected function closeAdaptor($adapObj)
	{
		if (is_object($adapObj) === true) {
			try {
				@$adapObj->adaptor->query("KILL CONNECTION_ID()");
			} catch (\Exception $e) {
				//nothing, its just an interupted execution (pid went away)
			}
		}
	}
	protected function getReplicaAdaptor($connObj)
	{
		//the replica connection, or null if the replica cannot be used right now. Never throws, the master is the fallback
		$guid	= $connObj->getGuid();
		if (array_key_exists($guid, $this->_repObjs) === true) {
			$repObj		= $this->_repObjs[$guid];
			if (($repObj->last + $repObj->maxWait - 5) >= time() || $this->isAlive($repObj) === true) {
				return $repObj;
			}
			$this->dropReplica($guid);
		}
		if ($this->_repRetryAt > microtime(true)) {
			return null;
		}
		try {
			//a new connection is never verified, we may have been sent to another replica that is further behind
			$repObj						= $this->newAdaptor($connObj, "replica");
			$this->_repObjs[$guid]		= $repObj;
			if ($this->_repDown === true) {
				$this->_repDown			= false;
				$this->notify("replicaUp", $repObj);
			}
			return $repObj;

		} catch (\Exception $e) {
			$this->_repRetryAt			= microtime(true) + $this->_repRetrySecs;
			if ($this->_repDown === false) {
				$this->_repDown			= true;
				$this->notify("replicaDown", null);
			}
			return null;
		}
	}
	protected function dropMaster($guid, $uncertain)
	{
		//$uncertain: the connection went away during a write, we do not know if or where that write landed
		$adapObj	= null;
		if (array_key_exists($guid, $this->_adapObjs) === true) {
			$adapObj	= $this->_adapObjs[$guid];
			unset($this->_adapObjs[$guid]);
			if ($adapObj->token !== "") {
				//writes made on this connection may not be on the replica yet, GTIDs are global so the token stays valid
				$this->addCarry($adapObj->token);
			}
			if ($uncertain === true && $adapObj->baseline !== null) {
				$this->_gtidLost[]	= $adapObj->baseline;
			}
			$this->setToken();
		}
		return $adapObj;
	}
	protected function dropReplica($guid)
	{
		$repObj		= null;
		if (array_key_exists($guid, $this->_repObjs) === true) {
			$repObj		= $this->_repObjs[$guid];
			unset($this->_repObjs[$guid]);
		}
		return $repObj;
	}

	//read your writes
	protected function gtidQuery($adapObj, $query, $qPs=null)
	{
		$adapObj->last	= time();
		$stmt			= $adapObj->adaptor->prepare($query);
		if ($qPs === null) {
			$stmt->execute();
		} else {
			$stmt->execute($qPs);
		}
		//the server puts a new line after every comma
		return preg_replace("/\s+/", "", (string) $stmt->fetchColumn());
	}
	protected function addCarry($token)
	{
		if ($this->_gtidCarry === "") {
			$this->_gtidCarry	= $token;
		} else {
			$this->_gtidCarry	.= "," . $token;
		}
		$this->_gtidCarryCount++;
	}
	protected function tidyCarry($adapObj)
	{
		//the carry is a list of overlapping sets, have the server merge them once in a while
		if ($this->_gtidCarryCount > 8) {
			try {
				$this->_gtidCarry		= $this->gtidQuery($adapObj, "SELECT GTID_SUBTRACT(?, '')", array($this->_gtidCarry));
				$this->_gtidCarryCount	= 1;
				$this->setToken();
			} catch (\Exception $e) {
			}
		}
	}
	protected function setToken()
	{
		$parts		= array();
		if ($this->_gtidCarry !== "") {
			$parts[]	= $this->_gtidCarry;
		}
		foreach ($this->_adapObjs as $adapObj) {
			if ($adapObj->token !== "") {
				$parts[]	= $adapObj->token;
			}
		}
		//overlapping sets are fine, MySQL normalises them
		$this->_gtidToken	= implode(",", $parts);
	}
	protected function bumpToken($adapObj)
	{
		//the token changed, $adapObj is the master connection that reported the change
		//if it contained the old token it also contains the new one, every other connection must be verified again
		$verified			= ($adapObj->verVer === $this->_gtidVer);
		$this->_gtidVer++;
		$this->setToken();
		if ($verified === true) {
			$adapObj->verVer	= $this->_gtidVer;
		}
	}
	protected function beforeWrite($adapObj)
	{
		if ($adapObj->baseline === null && $this->_gtidOk === true && $this->hasReplica() === true) {
			try {
				$adapObj->last	= time();
				$stmt			= $adapObj->adaptor->prepare("SELECT @@global.gtid_mode AS gMode, @@global.gtid_executed AS gSet");
				$stmt->execute();
				$row			= $stmt->fetch(\PDO::FETCH_ASSOC);
				if (is_array($row) === false || strtoupper((string) $row["gMode"]) != "ON") {
					throw new \Exception("GTID mode is not on");
				}
				$adapObj->baseline	= preg_replace("/\s+/", "", (string) $row["gSet"]);

			} catch (\Exception $e) {
				if ($this->isConnLost($e) === true) {
					throw $e;
				}
				//without GTIDs there is no way of telling if the replica has our writes
				$this->_gtidOk	= false;
				$this->notify("gtidUnavailable", $adapObj);
			}
		}
	}
	protected function afterWrite($connObj, $adapObj)
	{
		if ($adapObj->baseline === null || $this->_gtidOk === false || $this->hasReplica() === false) {
			return;
		} elseif ($adapObj->inTrans === true || $adapObj->adaptor->inTransaction() === true) {
			//not committed, nothing to wait for yet
			return;
		}
		try {
			$token	= $this->gtidQuery($adapObj, "SELECT GTID_SUBTRACT(@@global.gtid_executed, ?)", array($adapObj->baseline));
		} catch (\Exception $e) {
			//the write is in, but we could not get its position
			$this->dropMaster($connObj->getGuid(), true);
			return;
		}
		//an empty token is valid, a write that changes nothing has no GTID
		if ($token !== $adapObj->token) {
			$adapObj->token	= $token;
			$this->bumpToken($adapObj);
		}
		$this->tidyCarry($adapObj);
	}
	protected function writeFailed($connObj, $adapObj, $e)
	{
		if (is_object($adapObj) === true) {
			if ($this->isConnLost($e) === true) {
				$this->dropMaster($connObj->getGuid(), true);
			} else {
				//part of the write may be in, e.g. the first chunks of a large insert
				$this->afterWrite($connObj, $adapObj);
			}
		}
	}
	protected function resolveLost($adapObj)
	{
		//a master connection was lost during a write, so we never got the token for that write.
		//Everything this master has executed since the baseline of the lost connection covers it.
		//If the write never made it, or this primary has yet to apply it, there is nothing more we can know
		try {
			foreach ($this->_gtidLost as $baseline) {
				$token	= $this->gtidQuery($adapObj, "SELECT GTID_SUBTRACT(@@global.gtid_executed, ?)", array($baseline));
				if ($token !== "") {
					$this->addCarry($token);
				}
			}
		} catch (\Exception $e) {
			return false;
		}
		$this->_gtidLost	= array();
		$this->bumpToken($adapObj);
		return true;
	}
	protected function getReadAdaptor($connObj)
	{
		//the connection that gets to serve a read
		$guid	= $connObj->getGuid();
		if (array_key_exists($guid, $this->_adapObjs) === true) {
			$adapObj	= $this->_adapObjs[$guid];
			if ($adapObj->inTrans === true || $adapObj->adaptor->inTransaction() === true) {
				//reads inside a transaction must see the transaction
				$this->_repStats["masterReads"]++;
				return $this->getAdaptor($connObj);
			}
		}
		if (array_key_exists($guid, $this->_masterOnly) === true || $this->_gtidOk === false || count($this->_gtidLost) > 0) {
			return $this->getMasterForRead($connObj);
		}
		$repObj	= $this->getReplicaAdaptor($connObj);
		if ($repObj === null) {
			return $this->getMasterForRead($connObj);
		} elseif ($this->_gtidToken === "" || $repObj->verVer === $this->_gtidVer) {
			return $repObj;
		} elseif ($this->replicaHasToken($connObj, $repObj) === true) {
			return $repObj;
		} else {
			return $this->getMasterForRead($connObj);
		}
	}
	protected function getMasterForRead($connObj)
	{
		$adapObj	= $this->getAdaptor($connObj);
		$this->_repStats["masterReads"]++;
		if (is_object($adapObj) === true) {
			if (count($this->_gtidLost) > 0) {
				$this->resolveLost($adapObj);
			}
			if ($this->_gtidToken !== "" && $adapObj->verVer !== $this->_gtidVer) {
				$this->masterSync($adapObj);
			}
		}
		return $adapObj;
	}
	protected function masterSync($adapObj)
	{
		//this master connection has not seen the current token. After a failover, or when another client
		//of ours wrote to a different primary, the member can be accepting queries before it has applied
		//everything from the others. Give it a moment to catch up, once per token
		try {
			if ($this->gtidQuery($adapObj, "SELECT GTID_SUBSET(?, @@global.gtid_executed)", array($this->_gtidToken)) !== "1") {
				//never a timeout of 0, that waits forever
				$secs	= max(1, intval(ceil($this->_masterWaitSecs)));
				if ($this->gtidQuery($adapObj, "SELECT WAIT_FOR_EXECUTED_GTID_SET(?, ?)", array($this->_gtidToken, $secs)) !== "0") {
					$this->notify("masterBehind", $adapObj);
				}
			}
		} catch (\Exception $e) {
			//if the connection is the problem the read that follows will throw
		}
		$adapObj->verVer	= $this->_gtidVer;
	}
	protected function replicaHasToken($connObj, $repObj)
	{
		//the check must run on the connection that will serve the read, it says nothing about any other server
		$now	= microtime(true);
		if (
			$this->_gtidPendingSince !== null
			&& ($now - $this->_gtidPendingSince) >= $this->_repCheckSecs
			&& ($now - $repObj->lastCheck) < $this->_repCheckSecs
		) {
			//has been behind for a while, dont test on every read
			$this->lagAlarm($repObj, $now);
			return false;
		}

		$this->tidyCarry($repObj);
		$repObj->lastCheck	= $now;
		$this->_repStats["checks"]++;
		try {
			//non blocking, a read does not wait for the replica, it goes to the master
			$isSubset	= $this->gtidQuery($repObj, "SELECT GTID_SUBSET(?, @@global.gtid_executed)", array($this->_gtidToken));
		} catch (\Exception $e) {
			$this->_repStats["checksFailed"]++;
			if ($this->isConnLost($e) === true) {
				$this->dropReplica($connObj->getGuid());
			}
			return false;
		}
		if ($isSubset === "1") {
			$repObj->verVer	= $this->_gtidVer;
			if ($this->_gtidPendingSince !== null) {
				if ($this->_gtidAlarmLast !== null) {
					$this->notify("replicaRecovered", $repObj);
				}
				$this->_gtidPendingSince	= null;
				$this->_gtidAlarmLast		= null;
			}
			return true;
		}

		$this->_repStats["checksFailed"]++;
		if ($this->_gtidPendingSince === null) {
			$this->_gtidPendingSince	= $now;
		}
		$this->lagAlarm($repObj, $now);
		return false;
	}
	protected function lagAlarm($repObj, $now)
	{
		//a token that does not verify is never expired back to the replica, we keep reading from the master and make noise
		if (
			($now - $this->_gtidPendingSince) >= $this->_repAlarmSecs
			&& ($this->_gtidAlarmLast === null || ($now - $this->_gtidAlarmLast) >= $this->_repAlarmSecs)
		) {
			$this->_gtidAlarmLast	= $now;
			$this->notify("replicaBehind", $repObj);
		}
	}
	protected function notify($state, $adapObj)
	{
		//states: replicaBehind, replicaRecovered, replicaDown, replicaUp, masterBehind, gtidUnavailable
		$rObj					= new \stdClass();
		$rObj->state			= $state;
		$rObj->time				= time();
		$rObj->hostname			= $this->_repHostname;
		if (is_object($adapObj) === true) {
			$rObj->hostname		= $adapObj->hostname;
		}
		$rObj->token			= $this->_gtidToken;
		$rObj->pendingSecs		= null;
		if ($this->_gtidPendingSince !== null) {
			$rObj->pendingSecs	= round(microtime(true) - $this->_gtidPendingSince, 3);
		}
		if ($this->_repCb !== null) {
			try {
				call_user_func_array($this->_repCb, array($this, $rObj));
			} catch (\Exception $e) {
			}
		} elseif ($state != "replicaRecovered" && $state != "replicaUp") {
			//never silent
			error_log("MTM-Database: " . $state . ", host: " . $rObj->hostname . ", pending secs: " . $rObj->pendingSecs . ", token: " . $rObj->token);
		}
	}

	//routing
	protected function getQueryType($query)
	{
		//read:		can be served by the replica
		//master:	does not change data, but depends on the state of the master or its session
		//write:	everything else. Unknown statements are writes, that is the safe side
		//begin|end: writes that open or close a transaction
		$query	= strtolower(preg_replace("/^(\s+|\(|\/\*.*?\*\/|(--|#)[^\n]*(\n|$))+/s", "", $query));
		if (preg_match("/^(select|show|describe|desc|explain|with)\b/", $query, $match) == 1) {
			if (($match[1] == "with" || $match[1] == "explain") && preg_match("/\b(insert|update|delete|replace)\b/", $query) == 1) {
				return "write";
			} elseif (preg_match("/\bfor\s+(update|share)\b|\block\s+in\s+share\s+mode\b|\binto\s+(outfile|dumpfile)\b|@|\b(last_insert_id|found_rows|row_count|get_lock|release_lock|release_all_locks|is_free_lock|is_used_lock)\s*\(/", $query) == 1) {
				//locking reads, user variables and functions that belong to the session
				return "master";
			} elseif ($match[1] == "show" && preg_match("/^show\s+(warnings|errors|count)\b/", $query) == 1) {
				return "master";
			} else {
				return "read";
			}
		} elseif (preg_match("/^(begin|start\s+transaction)\b|^set\s+(session\s+|@@(session\.)?)?autocommit\s*=\s*(0|off|false)\b/", $query) == 1) {
			return "begin";
		} elseif (preg_match("/^(commit|rollback)\b(?!\s+(work\s+)?to\b)|^set\s+(session\s+|@@(session\.)?)?autocommit\s*=\s*(1|on|true)\b/", $query) == 1) {
			return "end";
		} else {
			return "write";
		}
	}
	protected function connFailed($connObj, $e)
	{
		//a dead master connection is of no use, the next call gets a new one
		if ($this->isConnLost($e) === true) {
			$this->dropMaster($connObj->getGuid(), false);
		}
	}
	
	//everything below replaces or wraps a method in Methods.php
	protected function getAdaptor($connObj, $resursive=false)
	{
		if ($this->_routeObj !== null) {
			//a read that has been routed to the replica
			return $this->_routeObj;
		}
		//the master connection
		try {
			
			$guid	= $connObj->getGuid();
			if (array_key_exists($guid, $this->_adapObjs) === true) {
				$adapObj	= $this->_adapObjs[$guid];
				if (($adapObj->last + $adapObj->maxWait - 5) >= time() || $this->isAlive($adapObj) === true) {
					return $adapObj;
				}
				//no good, redo the adaptor
				$this->dropMaster($guid, false);
			}
			$adapObj					= $this->newAdaptor($connObj, "master");
			$this->_adapObjs[$guid]		= $adapObj;
			return $adapObj;
			
		} catch (\Exception $e) {
			$this->exceptionHandler($e);
		}
	}
	public function terminateClient($connObj)
	{
		//writes made by the client stay in the token
		$this->closeAdaptor($this->dropMaster($connObj->getGuid(), false));
		$this->closeAdaptor($this->dropReplica($connObj->getGuid()));
		unset($this->_masterOnly[$connObj->getGuid()]);
		return $this;
	}
	public function getAll($connObj, $query, $qPs)
	{
		return $this->routeQuery($connObj, $query, function() use ($connObj, $query, $qPs) {
			return parent::getAll($connObj, $query, $qPs);
		});
	}
	public function getRow($connObj, $query, $qPs)
	{
		return $this->routeQuery($connObj, $query, function() use ($connObj, $query, $qPs) {
			return parent::getRow($connObj, $query, $qPs);
		});
	}
	public function insert($connObj, $tableName, &$rows, $dupAction)
	{
		return $this->writeCall($connObj, "write", function() use ($connObj, $tableName, &$rows, $dupAction) {
			return parent::insert($connObj, $tableName, $rows, $dupAction);
		});
	}
	public function update($connObj, $tableName, $row, $query, $qPs)
	{
		return $this->writeCall($connObj, "write", function() use ($connObj, $tableName, $row, $query, $qPs) {
			return parent::update($connObj, $tableName, $row, $query, $qPs);
		});
	}
	public function delete($connObj, $tableName, $query, $qPs)
	{
		return $this->writeCall($connObj, "write", function() use ($connObj, $tableName, $query, $qPs) {
			return parent::delete($connObj, $tableName, $query, $qPs);
		});
	}
	protected function exceptionHandler($e)
	{
		if ($this->_routeObj !== null) {
			//a read on the replica failed. Not an error yet, routeQuery() lets the master try
			throw $e;
		}
		if ($this->_rawEx === null) {
			$this->_rawEx	= $e;
		}
		parent::exceptionHandler($e);
	}
	protected function routeQuery($connObj, $query, $call)
	{
		//$call runs the query in Methods.php, the connection it gets from getAdaptor() is decided here
		if ($this->hasReplica() === false) {
			return $call();
		}
		$type	= $this->getQueryType($query);
		if ($type == "read") {
			$adapObj	= $this->getReadAdaptor($connObj);
			if (is_object($adapObj) === true && $adapObj->role == "replica") {
				$this->_routeObj	= $adapObj;
				try {
					$rData				= $call();
					$this->_routeObj	= null;
					$this->_repStats["replicaReads"]++;
					return $rData;
				} catch (\Exception $e) {
					//the replica could not serve the read, the master gets to try
					$this->_routeObj	= null;
					if ($this->isConnLost($e) === true) {
						$this->dropReplica($connObj->getGuid());
					}
					$this->getMasterForRead($connObj);
				}
			}
			return $this->masterCall($connObj, $call);
			
		} elseif ($type == "master") {
			return $this->masterCall($connObj, $call);
		} else {
			return $this->writeCall($connObj, $type, $call);
		}
	}
	protected function masterCall($connObj, $call)
	{
		//something that does not change data, on the master
		$this->_rawEx	= null;
		try {
			$rData	= $call();
		} catch (\Exception $e) {
			$this->connFailed($connObj, ($this->_rawEx !== null ? $this->_rawEx : $e));
			throw $e;
		}
		if ($this->_rawEx !== null) {
			//failed, but the exception callback chose not to throw
			$this->connFailed($connObj, $this->_rawEx);
		}
		return $rData;
	}
	protected function writeCall($connObj, $type, $call)
	{
		//a write, on the master. $type: write, begin or end
		if ($this->hasReplica() === false) {
			return $call();
		}
		$this->_rawEx	= null;
		$adapObj		= $this->getAdaptor($connObj);
		if (is_object($adapObj) === false) {
			return $call();
		}
		try {
			$this->beforeWrite($adapObj);
		} catch (\Exception $e) {
			$this->writeFailed($connObj, $adapObj, $e);
			$this->exceptionHandler($e);
			return null;
		}
		try {
			$rData	= $call();
		} catch (\Exception $e) {
			$this->writeFailed($connObj, $adapObj, ($this->_rawEx !== null ? $this->_rawEx : $e));
			throw $e;
		}
		if ($this->_rawEx !== null) {
			//failed, but the exception callback chose not to throw
			$this->writeFailed($connObj, $adapObj, $this->_rawEx);
			return $rData;
		}
		if ($type == "begin") {
			$adapObj->inTrans	= true;
		} elseif ($type == "end") {
			$adapObj->inTrans	= false;
		}
		$this->afterWrite($connObj, $adapObj);
		return $rData;
	}
}
