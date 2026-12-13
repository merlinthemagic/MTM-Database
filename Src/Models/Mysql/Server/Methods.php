<?php
//� 2023 Martin Peter Madsen
namespace MTM\Database\Models\Mysql\Server;

abstract class Methods extends Adaptors
{
	protected $_termCbs=array();

	public function getNewClient($dbName)
	{
		$rObj	= new \MTM\Database\Models\Mysql\Client\Zulu();
		if ($dbName !== null) {
			$rObj->setDatabaseName($dbName);
		}
		$rObj->setParent($this);
		return $rObj;
	}
	public function terminateClient($connObj)
	{
		//writes made by the client stay in the token
		$this->closeAdaptor($this->dropMaster($connObj->getGuid(), false));
		$this->closeAdaptor($this->dropReplica($connObj->getGuid()));
		return $this;
	}
	public function getMaxPacket($connObj)
	{
		return $this->getAdaptor($connObj)->maxPacket;
	}
	public function getMaxPreparedCount($connObj)
	{
		return $this->getAdaptor($connObj)->maxPrepCount;
	}
	public function getTransaction($connObj)
	{
		return $this->getAdaptor($connObj)->trans;
	}
	
	//Select
	public function getAll($connObj, $query, $qPs)
	{
		try {
			
			return $this->runQuery($connObj, $query, $qPs, "all");
			
		} catch(\Exception $e) {
			$this->connFailed($connObj, $e);
			$this->exceptionHandler($e);
		}
	}
	public function getRow($connObj, $query, $qPs)
	{
		try {
			
			$query			= trim($query);
			if (preg_match("/^select/i", $query) == 1 && preg_match("/limit/i", $query) == 0) {
				//select query does not have a limit in it get row implies a single return
				//adding limit 1 when retriving a single row is faster
				$query	.= "
						LIMIT 1";
			}
			return $this->runQuery($connObj, $query, $qPs, "row");
			
		} catch(\Exception $e) {
			$this->connFailed($connObj, $e);
			$this->exceptionHandler($e);
		}
	}
	public function getCell($connObj, $query, $qPs)
	{
		$row		= $this->getRow($connObj, $query, $qPs);
		if ($row !== null) {
			return current($row);
		} else {
			return null;
		}
	}
	
	//Insert, pass data by referance, we are duplicating the data, so no changes will be made
	//without referace we would have the data in 3 places
	public function insert($connObj, $tableName, &$rows, $dupAction)
	{
		$adapObj	= null;
		try {
			
			$adapObj		= $this->getAdaptor($connObj);
			$adapObj->last	= time();
			$this->beforeWrite($adapObj);
			//prep the rows
			if (is_array($rows) === true) {
				if (is_array(current($rows)) === false) {
					//must be 2 dimentional array, this is a single row insert
					$rows	= array($rows);
				}
				$rowCount	= count($rows);
				if ($rowCount > 0) {
					$colOrder	= current($rows);
					ksort($colOrder);
					$colCount	= count($colOrder);
					
					if ($colCount > 0) {
						
						//get the columns we are inserting
						$colNames	= array();
						$qMarks		= array();
						$rowSize	= 0;
						$i=0;
						foreach ($colOrder as $colName => $colVal) {
							$colNames[] 		= $colName;
							$colPos[$colName] 	= $i++;
							$qMarks[]			= "?";
							$rowSize			+= strlen((string) $colVal);
						}
						
						$queries		= array();
						$qMarkStr		= "(" . implode(",", $qMarks) . ")";
						$maxPacket		= $this->getMaxPacket($connObj);
						$maxPrep		= $this->getMaxPreparedCount($connObj);
						
						
						//rough estimate of how many rows we should insert per query
						//this guards against huge queries failing because the server does not accept
						//large payloads. a major flaw is the $rowSize is only a sample from the very first row
						//however we compensate a bit by * 0.75, but its not solid logic
						$rowsPerQuery	= ceil(($maxPacket / $rowSize * 0.75));
						
						//Mysql only accepts a max number of prepared arguments that might
						//be smaller than the max packet would allow
						$iPerQuery		= floor($maxPrep / $colCount);
						if ($iPerQuery > 0 && $rowsPerQuery > $iPerQuery) {
							//the packet size is good, but we need to limit the prepared
							//statement count
							$rowsPerQuery	= $iPerQuery;
						}
						
						
						$rIdMax			= $rowCount - 1;
						
						$iValues		= array();
						$rValues		= array();
						$rCount			= 0;
						
						foreach ($rows as $rId => $row) {
							$rCount++;
							if (count($row) == $colCount) {
								ksort($row);
								foreach ($row as $cName => $cVal) {
									$iValues[]	= $cVal;
									if (isset($colPos[$cName]) === false) {
										throw new \Exception("Invalid Input: Row Key: " . $rId . ", has column name: " . $cName . " that is not consistant with other rows");
									}
								}
								$rValues[]	= $qMarkStr;
								
							} else {
								throw new \Exception("Invalid Input: Row Key: " . $rId . ", has: " . count($row) . " columns, it should have: " . $colCount);
							}
							
							if ($rId == $rIdMax || $rCount == $rowsPerQuery) {
								$queries[]		= array("iValues" => $iValues, "rValues" => $rValues);
								$iValues		= array();
								$rValues		= array();
								$rCount			= 0;
							}
						}
						
						//all rows are clean to insert
						$dubQuery	= "";
						$baseQuery	= "INSERT";
						if ($dupAction === true) {
							$baseQuery	.= " IGNORE";
						}
						
						$baseQuery	.= " INTO `".$connObj->getDatabaseName(). "`.`" . $tableName . "` (`" . implode("`, `", $colNames) . "`) VALUES ";
						
						if (is_array($dupAction) === true) {
							//will insert or if there is a duplicate update
							//Example: $dupAction[]	= array("column" => $colName, "action" => "if(VALUES(`".$colName."`) IS NOT NULL, VALUES(`".$colName."`), `".$colName."`)");
							//the above will replace values in a specific column if a duplicate is found
							foreach ($dupAction as $dubId => $dupData) {
								if (isset($dupData["column"]) === true && isset($dupData["action"]) === true) {
									$dupAction[$dubId]	= "`" . $dupData["column"] . "`=" . $dupData["action"];
								} else {
									throw new \Exception("Invalid Input. Duplication update array must contain column name and action");
								}
							}
							$dubQuery	.= " ON DUPLICATE KEY UPDATE " . implode(", ", $dupAction);
						}
						
						foreach ($queries as $aQuery) {
							$query			= $baseQuery . implode(", ", $aQuery["rValues"]) . $dubQuery;
							$adapObj->last	= time();
							$stmt			= $adapObj->adaptor->prepare($query);
							$stmt->execute($aQuery["iValues"]);
						}
						
						$newId	= null;
						if ($rowCount == 1) {
							$newId	= $adapObj->adaptor->lastInsertId();
						}
						$this->afterWrite($connObj, $adapObj);
						return $newId;
						
					} else {
						//no columns, nothing to do
						throw new \Exception("Invalid Input: No columns in the first row");
					}
				} else {
					//no rows, nothing to do
					throw new \Exception("Invalid Input: No rows to insert");
				}
			} else {
				throw new \Exception("Invalid Input: Rows");
			}
		} catch(\Exception $e) {
			$this->writeFailed($connObj, $adapObj, $e);
			$this->connFailed($connObj, $e);
			$this->exceptionHandler($e);
		}
	}
	public function update($connObj, $tableName, $row, $query, $qPs)
	{
		$adapObj	= null;
		try {
			
			$adapObj		= $this->getAdaptor($connObj);
			$adapObj->last	= time();
			$this->beforeWrite($adapObj);
			if (is_array($row) === true) {
				$colCount	= count($row);
				if ($colCount > 0) {
					if (is_array(current($row)) === false) {
						
						//need a unique parameter name for binding
						$qpVar	= ":qp_";
						if ($qPs === null) {
							$qPs	= array();
						} else {
							//find a variable that is not in the current QPs
							if (array_key_exists($qpVar, $qPs) === true) {
								$c=0;
								while (true) {
									$qpTest	= $qpVar . $c;
									if (array_key_exists($qpTest, $qPs) === false) {
										$qpVar	= $qpTest . "_";
										break;
									}
									$c++;
								}
							}
						}
						
						$update	= "UPDATE `".$connObj->getDatabaseName(). "`.`" . $tableName . "` SET";
						$x=0;
						foreach ($row as $key => $val) {
							$curQp			= $qpVar . $x;
							$qPs[$curQp]	= $val;
							$update .= " `".$key."`=" . $curQp;
							$x++;
							
							if ($colCount > $x) {
								$update .= ",";
							}
						}
						
						if ($query !== null) {
							$update	.= " WHERE " . $query;
						}
						$adapObj->last	= time();
						$stmt			= $adapObj->adaptor->prepare($update);
						$stmt->execute($qPs);
						$this->afterWrite($connObj, $adapObj);
						
					} else {
						throw new \Exception("Invalid Input: Row");
					}
					
				} else {
					throw new \Exception("Invalid Input: No columns in the row");
				}
			} else {
				throw new \Exception("Invalid Input: Row");
			}
			
		} catch(\Exception $e) {
			$this->writeFailed($connObj, $adapObj, $e);
			$this->connFailed($connObj, $e);
			$this->exceptionHandler($e);
		}
	}
	public function delete($connObj, $tableName, $query, $qPs)
	{
		$adapObj	= null;
		try {
			
			$adapObj		= $this->getAdaptor($connObj);
			$adapObj->last	= time();
			$this->beforeWrite($adapObj);
			$delete	= "DELETE FROM `".$connObj->getDatabaseName(). "`.`" . $tableName . "`";
			if ($query !== null) {
				$delete	.= " WHERE " . $query;
			}
			
			$adapObj->last	= time();
			$stmt			= $adapObj->adaptor->prepare($delete);
			if ($qPs === null) {
				$stmt->execute();
			} else {
				//use parameters
				$stmt->execute($qPs);
			}
			$this->afterWrite($connObj, $adapObj);
			
		} catch(\Exception $e) {
			$this->writeFailed($connObj, $adapObj, $e);
			$this->connFailed($connObj, $e);
			$this->exceptionHandler($e);
		}
	}
}
