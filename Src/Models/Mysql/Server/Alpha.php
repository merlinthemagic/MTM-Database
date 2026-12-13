<?php
//� 2023 Martin Peter Madsen
namespace MTM\Database\Models\Mysql\Server;

abstract class Alpha extends \MTM\Utilities\Tools\Validations\V1
{
	protected $_hostname=null;
	protected $_dbUsername=null;
	protected $_dbPassword=null;
	protected $_dbPort=3306;
	protected $_sslObj=null;
	
	//optional replica that serves the reads. Nothing is inherited from the master, the replica has its own settings
	protected $_repHostname=null;
	protected $_repUsername=null;
	protected $_repPassword=null;
	protected $_repPort=3306;
	protected $_repSslObj=null;
	
	protected $_debug=false;
	protected $_exRewrites=array();
	
	
	public function __construct()
	{
		//default exception rewrites
		$this->setExceptionRewrite("1062", "Duplicate Entry", 18775);//duplicate in unique index
		$this->setExceptionRewrite("42S01", "Table or view already exists", 18781);//duplicate table
		$this->setExceptionRewrite("42S02", "Table or view does not exist", 18782);//table does not exist
		$this->setExceptionRewrite("40000", "Transaction rollback", 18786);//rollback
		
		$this->setExceptionRewrite("2006", "Database server has gone away", 18790);//MySQL server has gone away
		$this->setExceptionRewrite("08S01", "Database server shutdown in progress", 18791);//MySQL server is going away
		$this->setExceptionRewrite("1290", "Database server is read only", 18792);//MySQL server is going away
		$this->setExceptionRewrite("2002", "Database server connect time out", 18793);//MySQL server is going away
	}
	public function setHostname($hostname)
	{
		$this->isStrMax($hostname, 255, true);
		$this->_hostname	= $hostname;
	}
	public function getHostname()
	{
		return $this->_hostname;
	}
	public function getDebug()
	{
		return $this->_debug;
	}
	public function setDebug($bool)
	{
		$this->_debug	= $bool;
		return $this;
	}
	public function setConnectionDetail($username, $password, $port=3306)
	{
		$this->isStr($username, true);
		$this->isStr($password, true);
		$this->isint($port, true);
		$this->_dbUsername	= $username;
		$this->_dbPassword	= $password;
		$this->_dbPort		= $port;
		
		return $this;
	}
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
	protected function replicaChanged()
	{
	}
	public function setExceptionRewrite($dbCode, $exMsg="", $exCode=0)
	{
		//allows thrown exceptions to be rewritten to fit your needs
		if (is_int($dbCode) === false && is_string($dbCode) === false) {
			throw new \Exception("Invalid database error code");
		} elseif (is_string($exMsg) === false) {
			throw new \Exception("Invalid exception mesage");
		} elseif (is_int($exCode) === false) {
			throw new \Exception("Invalid exception code");
		} elseif (array_key_exists($dbCode, $this->_exRewrites) === false) {
			$this->_exRewrites[$dbCode]	= new \stdClass();
		}
		$dbCode			= (string) $dbCode;
		$obj			= $this->_exRewrites[$dbCode];
		$obj->dbCode	= $dbCode;
		$obj->exMsg		= $exMsg;
		$obj->exCode	= $exCode;
		
		return $this;
	}
}