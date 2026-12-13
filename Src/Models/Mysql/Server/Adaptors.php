<?php
//© 2026 Martin Peter Madsen
namespace MTM\Database\Models\Mysql\Server;

abstract class Adaptors extends Alpha
{
	//Connections and the routing between master and replica.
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

	protected $_adapObjs=array(); //master connections by client guid
	protected $_repObjs=array(); //replica connections by client guid
	protected $_waitTimeoutErr=false;
	protected $_connTimeout=60;
	protected $_exCb=null;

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
	protected $_repStats=array("replicaReads" => 0, "masterReads" => 0, "checks" => 0, "checksFailed" => 0);

	public function waitTimeoutHandler($errno, $errstr, $errfile=null, $errline=null)
	{
		$this->_waitTimeoutErr	= true;
		return $this;
	}
	public function setConnectTimeout($secs)
	{
		$this->_connTimeout	= $secs;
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
	protected function getAdaptor($connObj)
	{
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
		if ($connObj->getMasterOnly() === true || $this->_gtidOk === false || count($this->_gtidLost) > 0) {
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
	protected function fetch($adapObj, $query, $qPs, $mode)
	{
		$adapObj->last	= time();
		$stmt			= $adapObj->adaptor->prepare($query);
		if ($qPs === null) {
			$stmt->execute();
		} else {
			//use parameters
			$stmt->execute($qPs);
		}
		if ($mode == "all") {
			$rows	= $stmt->fetchAll(\PDO::FETCH_ASSOC);
			if (count($rows) == 0) {
				$rows	= null;
			}
			return $rows;
		} else {
			$row	= $stmt->fetch(\PDO::FETCH_ASSOC);
			if ($row === false) {
				$row	= null;
			}
			return $row;
		}
	}
	protected function runQuery($connObj, $query, $qPs, $mode)
	{
		if ($this->hasReplica() === false) {
			return $this->fetch($this->getAdaptor($connObj), $query, $qPs, $mode);
		}

		$type	= $this->getQueryType($query);
		if ($type == "read") {
			$adapObj	= $this->getReadAdaptor($connObj);
			if ($adapObj->role == "replica") {
				try {
					$rData	= $this->fetch($adapObj, $query, $qPs, $mode);
					$this->_repStats["replicaReads"]++;
					return $rData;
				} catch (\Exception $e) {
					//the replica could not serve the read, the master gets to try
					if ($this->isConnLost($e) === true) {
						$this->dropReplica($connObj->getGuid());
					}
					$adapObj	= $this->getMasterForRead($connObj);
				}
			}
			return $this->fetch($adapObj, $query, $qPs, $mode);

		} elseif ($type == "master") {
			return $this->fetch($this->getAdaptor($connObj), $query, $qPs, $mode);
		}

		$adapObj	= $this->getAdaptor($connObj);
		try {
			$this->beforeWrite($adapObj);
			$rData	= $this->fetch($adapObj, $query, $qPs, $mode);
		} catch (\Exception $e) {
			$this->writeFailed($connObj, $adapObj, $e);
			throw $e;
		}
		if ($type == "begin") {
			$adapObj->inTrans	= true;
		} elseif ($type == "end") {
			$adapObj->inTrans	= false;
		}
		$this->afterWrite($connObj, $adapObj);
		return $rData;
	}
	protected function connFailed($connObj, $e)
	{
		//a dead master connection is of no use, the next call gets a new one
		if ($this->isConnLost($e) === true) {
			$this->dropMaster($connObj->getGuid(), false);
		}
	}
	protected function exceptionHandler($e)
	{
		//quash the original exception and issue a generic one
		//otherwise the exception might leak data database might bubble
		//e.g. SQLSTATE[HY000] [1044] Access denied for user 'XXXXX'@'%' to database 'XXXXX' - Code: 1044
		//set the error code so error handlers can still understand what is going on, the dangerous part is in the message
		//if you dont want to leak the code, rewrite it
		
		try {
		
			$dbCode	= $e->getCode();
			if (strpos($e->getMessage(), "violation: 1062 Duplicate entry") !== false) {
				$dbCode	= 1062;
			} elseif (strpos($e->getMessage(), "General error: 2006 MySQL server has gone away") !== false) {
				$dbCode	= 2006;
			} elseif (strpos($e->getMessage(), "General error: 1290 The MySQL server is running with the --read-only option so it cannot execute this statement") !== false) {
				$dbCode	= 1290;
			}
			
			if (array_key_exists($dbCode, $this->_exRewrites) === true) {
				$rwObj	= $this->_exRewrites[$dbCode];
				throw new \Exception($rwObj->exMsg, $rwObj->exCode);
				
			} elseif ($this->getDebug() === true) {
				//want all errors to be thrown as exceptions rather that PDOExceptions (can use string codes)
				$errMsg		= $e->getMessage();
				$errCode	= $e->getCode();
				if (ctype_digit((string) $errCode) === false) {
					$errMsg		.= " --- '".$errCode."'";
					$errCode	= 18622;
				}
				throw new \Exception($errMsg, $errCode);
				
			} else {
				//default
				throw new \Exception("MAC-DB", 0);
			}
			
		} catch(\Exception $e2) {
			$reThrow	= true;
			if ($this->_exCb !== null) {
				try {
					$reThrow	= call_user_func_array($this->_exCb, array($this, $e2));
				} catch(\Exception $e3) {
				}
			}
			if ($reThrow === true) {
				throw $e2;
			}
		}
	}
}