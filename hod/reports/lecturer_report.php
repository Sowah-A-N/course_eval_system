<?php
require_once '../../config/database.php';
require_once '../../config/constants.php';
require_once '../../includes/session.php';
require_once '../../includes/audit.php';
require_once '../../includes/export.php';
start_secure_session();
check_login();
if($_SESSION['role_id'] !== ROLE_HOD){$_SESSION['flash_message']='Access denied. You do not have permission to view this page.';$_SESSION['flash_type']='error';header("Location:../../login.php");exit();}
$department_id=$_SESSION['department_id'];
$page_title='Lecturer Performance Report';
// Tokenless: a lecturer's evaluations are the course-scope evaluations for the
// courses they teach (via course_lecturers), linked directly by e.course_id.
$query="SELECT u.user_id,u.f_name,u.l_name,COUNT(DISTINCT e.evaluation_id)as total_evals,
AVG(CAST(r.response_value AS DECIMAL(10,2)))as avg_rating
FROM user_details u
LEFT JOIN course_lecturers cl ON u.user_id=cl.lecturer_user_id
LEFT JOIN evaluations e ON e.course_id=cl.course_id AND e.scope='course'
LEFT JOIN responses r ON e.evaluation_id=r.evaluation_id
WHERE u.department_id=? AND u.role_id=?
GROUP BY u.user_id
ORDER BY avg_rating DESC";
$stmt=mysqli_prepare($conn,$query);
$role=ROLE_LECTURER;
mysqli_stmt_bind_param($stmt,"ii",$department_id,$role);
mysqli_stmt_execute($stmt);
$result=mysqli_stmt_get_result($stmt);
$lecturers=[];
while($row=mysqli_fetch_assoc($result)){
$row['avg_rating']=$row['total_evals']>=MIN_RESPONSE_COUNT&&$row['avg_rating']?round($row['avg_rating'],2):null;
$lecturers[]=$row;
}
if(ces_export_requested()){
$sheet=[['Lecturer','Evaluations','Average rating (1–5)','Note']];
foreach($lecturers as $l)$sheet[]=[$l['f_name'].' '.$l['l_name'],ces_x((int)$l['total_evals'],'int'),ces_x($l['avg_rating'],'dec'),$l['avg_rating']!==null?'':($l['total_evals']>0?'Too few evaluations to show':'No evaluations yet')];
$dep=mysqli_fetch_row(mysqli_query($conn,"SELECT dep_name FROM department WHERE t_id=".(int)$department_id))[0]??'';
ces_export_report($conn,'lecturers','Lecturer Performance Report',[['Department',$dep],['Period','All semesters']],['Lecturers'=>$sheet]);
}
require_once '../../includes/header.php';
?>
<style>
.lecturer-table{background:white;border-radius:8px;overflow:hidden;box-shadow:0 2px 8px rgba(0,0,0,0.1)}
.lecturer-table table{width:100%;border-collapse:collapse}
.lecturer-table th{background:#f8f9fa;padding:15px;text-align:left;font-weight:600;border-bottom:2px solid #e0e0e0}
.lecturer-table td{padding:15px;border-bottom:1px solid #f0f0f0}
.lecturer-table tr:hover{background:#f8f9fa}
.rating-high{color:#28a745;font-weight:bold}
.rating-medium{color:#ffc107;font-weight:bold}
.rating-low{color:#dc3545;font-weight:bold}
</style>
<div class="page-header"><h1>Lecturer Performance Report</h1><p>Individual lecturer evaluation ratings</p></div>
<?php ces_export_buttons();?>
<div class="lecturer-table">
<table>
<thead><tr><th scope="col">Lecturer Name</th><th scope="col">Evaluations</th><th scope="col">Average Rating</th><th scope="col">Detail</th></tr></thead>
<tbody>
<?php foreach($lecturers as $lec): ?>
<tr>
<td><strong><?php echo htmlspecialchars($lec['f_name'].' '.$lec['l_name']);?></strong></td>
<td><?php echo $lec['total_evals'];?></td>
<td><?php if($lec['avg_rating']):
$class=$lec['avg_rating']>=4.0?'rating-high':($lec['avg_rating']>=3.0?'rating-medium':'rating-low');?>
<span class="<?php echo $class;?>"><?php echo $lec['avg_rating'];?>/5.0</span>
<?php else: ?>
<span style="color:#999;font-style:italic"><?php echo $lec['total_evals']>0?'Insufficient data':'No data';?></span>
<?php endif;?></td>
<td><a href="../../reports/explore.php?by=course&amp;lecturer_id=<?php echo $lec['user_id'];?>" style="color:#667eea;text-decoration:none;font-size:13px">View →</a></td>
</tr>
<?php endforeach;?>
</tbody>
</table>
</div>
<?php require_once '../../includes/footer.php';?>
