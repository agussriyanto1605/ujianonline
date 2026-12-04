<?php
declare(strict_types=1);

require __DIR__ . '/core/bootstrap.php';

require BASE_DIR . '/app/controllers/AuthController.php';
require BASE_DIR . '/app/controllers/StudentController.php';
require BASE_DIR . '/app/controllers/ExamApiController.php';
require BASE_DIR . '/app/controllers/TeacherController.php';
require BASE_DIR . '/app/controllers/AdminController.php';
require BASE_DIR . '/app/controllers/ReportsController.php';
require BASE_DIR . '/app/controllers/ExamToolsController.php';
require BASE_DIR . '/app/controllers/UserImportController.php';
require BASE_DIR . '/app/controllers/CardsController.php';
require BASE_DIR . '/app/controllers/ElearningController.php';
require BASE_DIR . '/app/controllers/PassageController.php';

// --- Routing ---
// Path diambil dari PATH_INFO (mod_php/php-fpm dengan rewrite) atau query ?r=
$path = $_SERVER['PATH_INFO'] ?? ($_GET['r'] ?? '/');
$path = '/' . trim(parse_url($path, PHP_URL_PATH) ?: '/', '/');
$method = $_SERVER['REQUEST_METHOD'];

/**
 * Setiap entri: 'METODE /pola/:param' => [Controller::class, 'method']
 * :param ditangkap sebagai argumen berurutan ke method controller.
 */
$routes = [
    'GET /' => [AuthController::class, 'index'],
    'GET /login' => [AuthController::class, 'loginForm'],
    'POST /login' => [AuthController::class, 'loginSubmit'],
    'POST /logout' => [AuthController::class, 'logout'],
    'GET /ganti-password' => [AuthController::class, 'changePasswordForm'],
    'POST /ganti-password' => [AuthController::class, 'changePasswordSubmit'],
    'GET /profil-saya' => [AuthController::class, 'myProfileForm'],
    'POST /profil-saya' => [AuthController::class, 'myProfileSubmit'],

    // Siswa
    'GET /siswa/dashboard' => [StudentController::class, 'dashboard'],
    'GET /siswa/exam/:id/start' => [StudentController::class, 'startExamForm'],
    'POST /siswa/exam/:id/start' => [StudentController::class, 'startExamSubmit'],
    'GET /siswa/session/:id' => [StudentController::class, 'takeExam'],
    'GET /siswa/session/:id/result' => [StudentController::class, 'result'],

    // API ujian (autosave, heartbeat, submit, pelanggaran)
    'GET /exam-api/server-time' => [ExamApiController::class, 'serverTime'],
    'POST /exam-api/session/:id/save' => [ExamApiController::class, 'saveAnswer'],
    'POST /exam-api/session/:id/audio-play' => [ExamApiController::class, 'audioPlay'],
    'POST /exam-api/session/:id/recording' => [ExamApiController::class, 'uploadRecording'],
    'POST /exam-api/session/:id/photo' => [ExamApiController::class, 'uploadPhoto'],
    'POST /exam-api/session/:id/heartbeat' => [ExamApiController::class, 'heartbeat'],
    'POST /exam-api/session/:id/violation' => [ExamApiController::class, 'violation'],
    'GET /exam-api/session/:id/submit' => [ExamApiController::class, 'submit'],
    'POST /exam-api/session/:id/submit' => [ExamApiController::class, 'submit'],

    // Guru
    'GET /guru/dashboard' => [TeacherController::class, 'dashboard'],
    'GET /guru/subjects' => [TeacherController::class, 'subjects'],
    'POST /guru/subjects' => [TeacherController::class, 'subjectsCreate'],
    'POST /guru/subjects/:id/toggle' => [TeacherController::class, 'subjectToggle'],
    'GET /guru/subjects/:id/edit' => [TeacherController::class, 'subjectEditForm'],
    'POST /guru/subjects/:id/edit' => [TeacherController::class, 'subjectEditSubmit'],
    'POST /guru/subjects/:id/delete' => [TeacherController::class, 'subjectDelete'],
    'POST /guru/subjects/:id/delete-questions' => [TeacherController::class, 'subjectQuestionsDelete'],

    'GET /guru/questions' => [TeacherController::class, 'questions'],
    'GET /guru/questions/import' => [TeacherController::class, 'questionsImportForm'],
    'POST /guru/questions/import' => [TeacherController::class, 'questionsImportSubmit'],
    'GET /guru/questions/new' => [TeacherController::class, 'questionForm'],
    'POST /guru/questions/new' => [TeacherController::class, 'questionCreate'],
    'POST /guru/rich-preview' => [TeacherController::class, 'richPreview'],
    'POST /guru/omml-paste' => [TeacherController::class, 'ommlPaste'],
    'GET /guru/questions/:id/edit' => [TeacherController::class, 'questionEditForm'],
    'POST /guru/questions/:id/edit' => [TeacherController::class, 'questionEditSubmit'],
    'POST /guru/questions/:id/toggle' => [TeacherController::class, 'questionToggle'],
    'POST /guru/questions/:id/delete' => [TeacherController::class, 'questionDelete'],

    'GET /guru/passages' => [PassageController::class, 'index'],
    'GET /guru/passages/new' => [PassageController::class, 'form'],
    'POST /guru/passages/new' => [PassageController::class, 'create'],
    'GET /guru/passages/:id/edit' => [PassageController::class, 'editForm'],
    'POST /guru/passages/:id/edit' => [PassageController::class, 'editSubmit'],
    'POST /guru/passages/:id/delete' => [PassageController::class, 'delete'],

    'GET /guru/exams' => [TeacherController::class, 'exams'],
    'GET /guru/exams/new' => [TeacherController::class, 'examForm'],
    'POST /guru/exams/new' => [TeacherController::class, 'examCreate'],
    'GET /guru/exams/:id/edit' => [TeacherController::class, 'examEditForm'],
    'POST /guru/exams/:id/edit' => [TeacherController::class, 'examEditSubmit'],
    'GET /guru/exams/:id/questions' => [TeacherController::class, 'examQuestions'],
    'POST /guru/exams/:id/questions' => [TeacherController::class, 'examQuestionsSave'],
    'POST /guru/exams/:id/open-now' => [TeacherController::class, 'examOpenNow'],
    'POST /guru/exams/:id/delete' => [TeacherController::class, 'examDelete'],

    'GET /guru/exams/:id/monitor' => [TeacherController::class, 'monitor'],
    'GET /guru/exams/:id/monitor-data' => [TeacherController::class, 'monitorData'],
    'GET /guru/exams/:id/koreksi' => [TeacherController::class, 'koreksiPage'],
    'POST /guru/exams/:id/koreksi' => [TeacherController::class, 'koreksiSave'],
    'POST /guru/exams/:id/koreksi/rubrik' => [TeacherController::class, 'koreksiRubric'],
    'GET /guru/exams/:id/koreksi/csv' => [TeacherController::class, 'koreksiCsv'],
    'GET /guru/live' => [TeacherController::class, 'livePage'],
    'GET /guru/live-data' => [TeacherController::class, 'liveData'],
    'GET /guru/exams/:id/camera-wall' => [TeacherController::class, 'cameraWall'],
    'GET /guru/exams/:id/camera-wall-data' => [TeacherController::class, 'cameraWallData'],
    'GET /guru/sessions/:id/camera-log' => [TeacherController::class, 'sessionCameraLog'],
    'GET /guru/camera/photo/:photoId' => [TeacherController::class, 'cameraPhotoServe'],
    'GET /guru/camera/video/:recordingId' => [TeacherController::class, 'cameraVideoServe'],
    'GET /guru/sessions/:id/recordings' => [TeacherController::class, 'sessionRecordings'],
    'POST /guru/sessions/:id/action' => [TeacherController::class, 'sessionAction'],
    'GET /guru/sessions/:id/grade' => [TeacherController::class, 'gradeForm'],
    'POST /guru/sessions/:id/grade' => [TeacherController::class, 'gradeSubmit'],

    // Peserta, aktivitas, reset, kisi-kisi, daftar hadir, berita acara, preview
    'GET /guru/exams/:id/bermasalah' => [ExamToolsController::class, 'troubleshoot'],
    'POST /guru/exams/:id/bermasalah' => [ExamToolsController::class, 'troubleAction'],
    'GET /kartu' => [CardsController::class, 'index'],
    'POST /kartu/cetak' => [CardsController::class, 'resetPrint'],
    'POST /kartu/bersihkan' => [CardsController::class, 'clear'],
    'GET /guru/exams/:id/participants' => [ExamToolsController::class, 'participants'],
    'GET /guru/exams/:id/participants/:sid' => [ExamToolsController::class, 'participantDetail'],
    'POST /guru/exams/:id/reset-participant' => [ExamToolsController::class, 'resetParticipant'],
    'POST /guru/exams/:id/reset-all' => [ExamToolsController::class, 'resetAll'],
    'GET /guru/exams/:id/kisi-kisi' => [ExamToolsController::class, 'blueprint'],
    'GET /guru/exams/:id/daftar-hadir' => [ExamToolsController::class, 'attendance'],
    'GET /guru/exams/:id/berita-acara' => [ExamToolsController::class, 'eventReportForm'],
    'POST /guru/exams/:id/berita-acara' => [ExamToolsController::class, 'eventReportSave'],
    'GET /guru/exams/:id/preview' => [ExamToolsController::class, 'examPreview'],
    'GET /guru/questions/:id/preview' => [ExamToolsController::class, 'questionPreview'],
    'GET /guru/subjects/:id/preview' => [ExamToolsController::class, 'subjectPreview'],
    'GET /guru/reset-peserta' => [ExamToolsController::class, 'resetCenter'],
    'POST /guru/reset-peserta' => [ExamToolsController::class, 'resetSelected'],

    // E-Learning
    'GET /elearning' => [ElearningController::class, 'index'],
    'GET /elearning/new' => [ElearningController::class, 'courseForm'],
    'POST /elearning/new' => [ElearningController::class, 'courseCreate'],
    'GET /elearning/paket' => [ElearningController::class, 'packages'],
    'POST /elearning/paket' => [ElearningController::class, 'packageInstall'],
    'GET /elearning/file/:id' => [ElearningController::class, 'itemFile'],
    'GET /elearning/submission-file/:id' => [ElearningController::class, 'submissionFile'],
    'GET /elearning/items/:id' => [ElearningController::class, 'itemShow'],
    'GET /elearning/items/:id/edit' => [ElearningController::class, 'itemEditForm'],
    'POST /elearning/items/:id/edit' => [ElearningController::class, 'itemEditSubmit'],
    'POST /elearning/items/:id/delete' => [ElearningController::class, 'itemDelete'],
    'POST /elearning/items/:id/toggle' => [ElearningController::class, 'itemToggle'],
    'POST /elearning/items/:id/move' => [ElearningController::class, 'itemMove'],
    'POST /elearning/items/:id/complete' => [ElearningController::class, 'itemComplete'],
    'POST /elearning/items/:id/submit' => [ElearningController::class, 'submit'],
    'GET /elearning/items/:id/submissions' => [ElearningController::class, 'submissions'],
    'POST /elearning/submissions/:id/grade' => [ElearningController::class, 'grade'],
    'POST /elearning/topics/:id/edit' => [ElearningController::class, 'topicEdit'],
    'POST /elearning/topics/:id/delete' => [ElearningController::class, 'topicDelete'],
    'POST /elearning/topics/:id/move' => [ElearningController::class, 'topicMove'],
    'GET /elearning/:id' => [ElearningController::class, 'show'],
    'GET /elearning/:id/edit' => [ElearningController::class, 'courseEditForm'],
    'POST /elearning/:id/edit' => [ElearningController::class, 'courseEditSubmit'],
    'POST /elearning/:id/delete' => [ElearningController::class, 'courseDelete'],
    'POST /elearning/:id/publish' => [ElearningController::class, 'coursePublish'],
    'POST /elearning/:id/topics' => [ElearningController::class, 'topicCreate'],
    'GET /elearning/:id/items/new' => [ElearningController::class, 'itemForm'],
    'POST /elearning/:id/items/new' => [ElearningController::class, 'itemCreate'],
    'GET /elearning/:id/progress' => [ElearningController::class, 'progress'],
    'POST /elearning/:id/announcements' => [ElearningController::class, 'announcementCreate'],
    'POST /elearning/announcements/:id/delete' => [ElearningController::class, 'announcementDelete'],
    'POST /elearning/items/:id/comments' => [ElearningController::class, 'commentCreate'],
    'POST /elearning/comments/:id/delete' => [ElearningController::class, 'commentDelete'],
    'GET /elearning/:id/attendance' => [ElearningController::class, 'attendance'],
    'POST /elearning/:id/attendance' => [ElearningController::class, 'attendanceCreate'],
    'GET /elearning/attendance/:id' => [ElearningController::class, 'attendanceSheet'],
    'POST /elearning/attendance/:id' => [ElearningController::class, 'attendanceSave'],
    'POST /elearning/attendance/:id/delete' => [ElearningController::class, 'attendanceDelete'],
    'GET /elearning/:id/grades' => [ElearningController::class, 'grades'],

    // Admin
    'GET /admin/dashboard' => [AdminController::class, 'dashboard'],
    'GET /admin/users' => [AdminController::class, 'users'],
    'GET /admin/users/import' => [UserImportController::class, 'form'],
    'POST /admin/users/import' => [UserImportController::class, 'submit'],
    'GET /admin/users/import/template' => [UserImportController::class, 'template'],
    'GET /admin/users/import/akun' => [UserImportController::class, 'credentials'],
    'GET /admin/users/new' => [AdminController::class, 'userForm'],
    'POST /admin/users/new' => [AdminController::class, 'userCreate'],
    'GET /admin/users/:id/edit' => [AdminController::class, 'userEditForm'],
    'POST /admin/users/:id/edit' => [AdminController::class, 'userEditSubmit'],
    'POST /admin/users/:id/toggle' => [AdminController::class, 'userToggle'],
    'POST /admin/users/delete-students' => [AdminController::class, 'studentsBulkDelete'],
    'POST /admin/users/:id/delete' => [AdminController::class, 'userDelete'],

    'GET /admin/classes' => [AdminController::class, 'classes'],
    'POST /admin/classes' => [AdminController::class, 'classesCreate'],
    'POST /admin/classes/:id/toggle' => [AdminController::class, 'classToggle'],
    'GET /admin/classes/:id/edit' => [AdminController::class, 'classEditForm'],
    'POST /admin/classes/:id/edit' => [AdminController::class, 'classEditSubmit'],
    'POST /admin/classes/:id/delete' => [AdminController::class, 'classDelete'],

    'GET /admin/academic-years' => [AdminController::class, 'academicYears'],
    'POST /admin/academic-years' => [AdminController::class, 'academicYearsCreate'],
    'POST /admin/academic-years/:id/activate' => [AdminController::class, 'academicYearActivate'],

    'GET /admin/license' => [AdminController::class, 'licenseForm'],
    'POST /admin/license/activate' => [AdminController::class, 'licenseActivate'],
    'POST /admin/license/remove' => [AdminController::class, 'licenseRemove'],
    'GET /admin/settings' => [AdminController::class, 'settingsForm'],
    'POST /admin/settings' => [AdminController::class, 'settingsSubmit'],
    'GET /admin/server-metrics' => [AdminController::class, 'serverMetrics'],
    'GET /admin/cluster-status' => [AdminController::class, 'clusterStatus'],
    'GET /app-logo' => [AdminController::class, 'appLogo'],
    'GET /admin/school-logo' => [AdminController::class, 'schoolLogo'],
    'GET /admin/participant-photo/:id' => [AdminController::class, 'participantPhoto'],

    // Laporan
    'GET /administrasi' => [ExamToolsController::class, 'administration'],
    'GET /belum-ujian' => [ExamToolsController::class, 'notTaken'],

    'GET /laporan' => [ReportsController::class, 'index'],
    'GET /laporan/session/:id' => [ReportsController::class, 'sessionDetail'],
    'GET /laporan/exam/:id' => [ReportsController::class, 'examReport'],
    'GET /laporan/exam/:id/analisis' => [ExamToolsController::class, 'analysis'],
    'GET /laporan/exam/:id/analisis-hasil' => [ExamToolsController::class, 'resultAnalysis'],
    'GET /laporan/exam/:id/export' => [ExamToolsController::class, 'exportXlsx'],
];

// --- Pencocokan rute ---
$matchedHandler = null;
$matchedParams = [];
foreach ($routes as $pattern => $handler) {
    [$routeMethod, $routePath] = explode(' ', $pattern, 2);
    if ($routeMethod !== $method) continue;
    $regex = '#^' . preg_replace('#:([a-zA-Z_]+)#', '(?P<$1>[^/]+)', $routePath) . '$#';
    if (preg_match($regex, $path, $m)) {
        $matchedHandler = $handler;
        foreach ($m as $k => $v) {
            if (is_string($k)) $matchedParams[$k] = $v;
        }
        break;
    }
}

if (!$matchedHandler) {
    http_response_code(404);
    View::render('errors/404', []);
    exit;
}

// Gerbang lisensi: masa percobaan/kedaluwarsa dan fitur berlisensi.
License::gate($path);

[$controllerClass, $methodName] = $matchedHandler;
$controller = new $controllerClass();
try {
    $controller->$methodName(...array_values($matchedParams));
} catch (Throwable $e) {
    http_response_code(500);
    if ((bool) config_val('debug', false)) {
        echo '<pre>' . e($e->getMessage() . "\n" . $e->getTraceAsString()) . '</pre>';
    } else {
        View::render('errors/500', []);
    }
}
