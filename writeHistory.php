<?php 
	if(isset($_POST['uid'])){
		$uid=$_POST['uid'];
		//echo $uid;
	}
	else{
		$uid="unknown_user";
	}
	if(isset($_POST['history'])){
		$history = $_POST['history'];
	}
	else{
		$history = json_decode('{"user":"test"}');
	}
	if(isset($_POST['create_datetime'])){
		$create_datetime = $_POST['create_datetime'];
	}
	else{
		$create_datetime = "2/20/2025, 2:04:24 PM";
	}
	if(isset($_POST['thread_name'])){
		$thread_name = $_POST['thread_name'];
	}
	else{
		$thread_name = "2/20/2025, 2:04:24 PM";
	}

	$thread = '"'.$thread_name.'":{"create_datetime:"'.$create_datetime.'", "history:"'.$history."}";
	
	$filename = "history/".$uid.".json";
	
	if (file_exists($filename)){
		$file_text = file_get_contents($filename);
		
		$file_json = json_decode($file_text, true);		
		if($file_json[$thread_name]){
			array_push($file_json[$thread_name]['history'],$history);
		}
		else{
			$file_json[$thread_name]['create_datetime']=$create_datetime;
			$file_json[$thread_name]['history']=[$history];
		}
		$save_thread = json_encode($file_json);
		echo $save_thread;
	}
	else{
		$file_json[$thread_name]['create_datetime']=$create_datetime;
		$file_json[$thread_name]['history']=[$history];
		$save_thread = json_encode($file_json);
		echo $save_thread;
	}
	file_put_contents($filename, $save_thread);
?>