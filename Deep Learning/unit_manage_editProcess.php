<?php
/*
Gibbon: the flexible, open school platform
Founded by Ross Parker at ICHK Secondary. Built by Ross Parker, Sandra Kuipers and the Gibbon community (https://gibbonedu.org/about/)
Copyright © 2010, Gibbon Foundation
Gibbon™, Gibbon Education Ltd. (Hong Kong)

This program is free software: you can redistribute it and/or modify
it under the terms of the GNU General Public License as published by
the Free Software Foundation, either version 3 of the License, or
(at your option) any later version.

This program is distributed in the hope that it will be useful,
but WITHOUT ANY WARRANTY; without even the implied warranty of
MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the
GNU General Public License for more details.

You should have received a copy of the GNU General Public License
along with this program. If not, see <http://www.gnu.org/licenses/>.
*/

use Gibbon\Data\Validator;
use Gibbon\FileUploader;
use Gibbon\Filesystem\FileValidator;
use Gibbon\Contracts\Filesystem\FileHandler;
use Gibbon\Module\DeepLearning\Domain\UnitGateway;
use Gibbon\Module\DeepLearning\Domain\UnitTagGateway;
use Gibbon\Module\DeepLearning\Domain\UnitAuthorGateway;
use Gibbon\Module\DeepLearning\Domain\UnitPhotoGateway;
use Gibbon\Module\DeepLearning\Domain\UnitBlockGateway;

require_once '../../gibbon.php';

$_POST = $container->get(Validator::class)->sanitize($_POST, ['description' => 'HTML', 'teachersNotes' => 'HTML', 'letterToParents' => 'HTML', 'riskAssessment' => 'HTML', 'content*' => 'HTML']);

$deepLearningUnitID = $_POST['deepLearningUnitID'] ?? '';

$URL = $session->get('absoluteURL').'/index.php?q=/modules/Deep Learning/unit_manage_edit.php&deepLearningUnitID='.$deepLearningUnitID;

if (isActionAccessible($guid, $connection2, '/modules/Deep Learning/unit_manage_edit.php') == false) {
    $URL .= '&return=error0';
    header("Location: {$URL}");
    exit;
} else {

    // Proceed!
    $unitGateway = $container->get(UnitGateway::class);
    $unitTagGateway = $container->get(UnitTagGateway::class);
    $unitAuthorGateway = $container->get(UnitAuthorGateway::class);
    $unitPhotoGateway = $container->get(UnitPhotoGateway::class);
    $unitBlockGateway = $container->get(UnitBlockGateway::class);

    $highestAction = getHighestGroupedAction($guid, $_POST['address'], $connection2);
    $canEditUnit = $unitGateway->getUnitEditAccess($deepLearningUnitID, $session->get('gibbonPersonID'));
    if ($highestAction != 'Manage Units_all' && $canEditUnit != 'Y') {
        $URL .= '&return=error0';
        header("Location: {$URL}");
        exit;
    }

    $data = [
        'name'                   => $_POST['name'] ?? '',
        'status'                 => $_POST['status'] ?? 'Draft',
        'cost'                   => !empty($_POST['cost']) ? $_POST['cost'] : null,
        'location'               => $_POST['location'] ?? '',
        'provider'               => $_POST['provider'] ?? '',
        'majors'                 => $_POST['majors'] ?? '',
        'minors'                 => $_POST['minors'] ?? '',
        'enrolmentMin'           => $_POST['enrolmentMin'] ?? null,
        'enrolmentMax'           => $_POST['enrolmentMax'] ?? null,
        'description'            => $_POST['description'] ?? '',
        'teachersNotes'          => $_POST['teachersNotes'] ?? '',
        'letterToParents'        => $_POST['letterToParents'] ?? '',
        'riskAssessment'         => $_POST['riskAssessment'] ?? '',
        'timestampModified'      => date('Y-m-d H:i:s'),
        'gibbonPersonIDModified' => $session->get('gibbonPersonID'),
    ];

    // Ensure tags are uppercase and trimmed
    if (!empty($data['majors'])) {
        $data['majors'] = implode(',', array_filter(array_map(function ($item) {
            return trim(ucwords($item));
        }, explode(',', $data['majors']))));
    }

    if (!empty($data['minors'])) {
        $data['minors'] = implode(',', array_filter(array_map(function ($item) {
            return trim(ucwords($item));
        }, explode(',', $data['minors']))));
    }

    // Validate the required values are present
    if (empty($deepLearningUnitID) || empty($data['name']) ) {
        $URL .= '&return=error1';
        header("Location: {$URL}");
        exit;
    }

    // Validate the database relationships exist
    $unit = $unitGateway->getByID($deepLearningUnitID);
    if (empty($unit)) {
        $URL .= '&return=error2';
        header("Location: {$URL}");
        exit;
    }

    // Validate that this record is unique
    if (!$unitGateway->unique($data, ['name'], $deepLearningUnitID)) {
        $URL .= '&return=error7';
        header("Location: {$URL}");
        exit;
    }

    $fileUploader = $container->get(FileUploader::class);
    $fileUploader->getFileExtensions('Graphics/Design');
    $partialFail = false;
    $fileMetaData = null;

    // Move attached file, if there is one
    if (!empty($_FILES['headerImageFile']['tmp_name'])) {
        $file = $_FILES['headerImageFile'] ?? null;

        // Upload the file, return the /uploads relative path
        $data['headerImage'] = $fileUploader->uploadAndResizeImage($file, $data['name'], 2048, 90) ?: '';

        if (empty($data['headerImage'])) {
            $partialFail = true;
            $data['headerImage'] = $unit['headerImage'] ?? '';
        } else {
            $fileMetaData = $fileUploader->getFileMetaData($data['headerImage']);
        }

    } else {
        $data['headerImage'] = !empty($_POST['headerImage']) ? ($unit['headerImage'] ?? '') : '';
    }

    // Update the record
    $updated = $unitGateway->update($unit['deepLearningUnitID'], $data);

    // Record file tracking (only if new file uploaded)
    if (!empty($fileMetaData) && !empty($unit['deepLearningUnitID'])) {
        $gibbonFileID = $container->get(FileHandler::class)->recordFileUpload($fileMetaData, 'deepLearningUnit', $unit['deepLearningUnitID'], 'headerImage');

        if (empty($gibbonFileID)) {
            $partialFail = true;
        }
    }
    if (!$updated) {
        $partialFail = true;
    }
    
    // Update the authors
    $authors = $_POST['authors'] ?? [];
    $authorIDs = [];
    foreach ($authors as $person) {
        $authorData = [
            'deepLearningUnitID' => $deepLearningUnitID,
            'gibbonPersonID'     => $person['gibbonPersonID'],
        ];

        if ($person['gibbonPersonID'] == $session->get('gibbonPersonID')) {
            $authorData['timestamp'] = date('Y-m-d H:i:s');
        } else if ($person['gibbonPersonIDOriginal'] != $person['gibbonPersonID']) {
            $authorData['timestamp'] = null;
        }
        
        $deepLearningUnitAuthorID = $person['deepLearningUnitAuthorID'] ?? '';

        if (!empty($deepLearningUnitAuthorID)) {
            if (!$unitAuthorGateway->update($deepLearningUnitAuthorID, $authorData)) {
                $partialFail = true;
            }
        } else {
            $deepLearningUnitAuthorID = $unitAuthorGateway->insert($authorData);
            if (!$deepLearningUnitAuthorID) {
                $partialFail = true;
            }
        }

        $authorIDs[] = str_pad($deepLearningUnitAuthorID, 12, '0', STR_PAD_LEFT);
    }

    // Cleanup authors that have been deleted
    $unitAuthorGateway->deleteAuthorsNotInList($deepLearningUnitID, $authorIDs);

    // Update the itinerary blocks
    $blockOrder = $_POST['blockOrder'] ?? [];
    $blockSequence = 0;
    $blockIDs = [];

    foreach ($blockOrder as $index) {
        $blockData = [
            'deepLearningUnitID' => $deepLearningUnitID,
            'title'              => $_POST["title{$index}"] ?? '',
            'content'            => $_POST["content{$index}"] ?? '',
            'type'               => $_POST["type{$index}"] ?? 'Main',
            'sequenceNumber'     => $blockSequence,
        ];

        if (empty($blockData['title']) && empty($blockData['content'])) {
            continue;
        }

        $deepLearningUnitBlockID = $_POST["deepLearningUnitBlockID{$index}"] ?? '';

        if (!empty($deepLearningUnitBlockID)) {
            if (!$unitBlockGateway->update($deepLearningUnitBlockID, $blockData)) {
                $partialFail = true;
            }
        } else {
            $deepLearningUnitBlockID = $unitBlockGateway->insert($blockData);
            if (!$deepLearningUnitBlockID) {
                $partialFail = true;
            }
        }

        $blockIDs[] = str_pad($deepLearningUnitBlockID, 12, '0', STR_PAD_LEFT);
        $blockSequence++;
    }

    // Cleanup blocks that have been deleted
    $unitBlockGateway->deleteBlocksNotInList($deepLearningUnitID, $blockIDs);

    // Update the photos
    $photos = $_POST['photos'] ?? [];
    $photoOrder = $_POST['order'] ?? [];
    $photoSequence = !empty($photoOrder) ? max($photoOrder) + 1 : 0;
    $photoIDs = [];

    foreach ($photos as $index => $photo) {
        $photoMetaData = null;

        $photoData = [
            'deepLearningUnitID' => $unit['deepLearningUnitID'],
            'filePath'           => '',
            'caption'            => $photo['caption'] ?? '',
            'sequenceNumber'     => array_search($index, $photoOrder) ?? false,
        ];

        $deepLearningUnitPhotoID = $photo['deepLearningUnitPhotoID'] ?? '';
        if (!empty($deepLearningUnitPhotoID)) {
            $existingPhoto = $unitPhotoGateway->getByID($deepLearningUnitPhotoID);
            if (empty($existingPhoto) || $existingPhoto['deepLearningUnitID'] != $unit['deepLearningUnitID']) {
                $partialFail = true;
                continue;
            }
            $deepLearningUnitPhotoID = $existingPhoto['deepLearningUnitPhotoID'];
            $photoData['filePath'] = $existingPhoto['filePath'] ?? '';
        }

        if (!empty($_FILES['photos']['tmp_name'][$index]['fileUpload'])) {
            $file = [
                'name' => $_FILES['photos']['name'][$index]['fileUpload'] ?? '',
                'type' => $_FILES['photos']['type'][$index]['fileUpload'] ?? '',
                'tmp_name' => $_FILES['photos']['tmp_name'][$index]['fileUpload'] ?? '',
                'error' => $_FILES['photos']['error'][$index]['fileUpload'] ?? '',
                'size' => $_FILES['photos']['size'][$index]['fileUpload'] ?? '',
            ];
    
            // Upload the file, return the /uploads relative path
            $uploadedPath = $fileUploader->uploadAndResizeImage($file, $data['name'], 1024, 80);
            if (empty($uploadedPath)) {
                $partialFail = true;
            } else {
                $photoData['filePath'] = $uploadedPath;
                $photoMetaData = $fileUploader->getFileMetaData($uploadedPath);
            }
        }

        if (empty($photoData['filePath'])) {
            $partialFail = true;
            continue;
        }

        if ($photoData['sequenceNumber'] === false) {
            $photoData['sequenceNumber'] = $photoSequence;
            $photoSequence++;
        }

        if (!empty($deepLearningUnitPhotoID)) {
            if (!$unitPhotoGateway->update($deepLearningUnitPhotoID, $photoData)) {
                $partialFail = true;
            }
        } else {
            $deepLearningUnitPhotoID = $unitPhotoGateway->insert($photoData);
            if (!$deepLearningUnitPhotoID) {
                $partialFail = true;
            }
        }

        if (!empty($photoMetaData) && !empty($deepLearningUnitPhotoID)) {
            $gibbonFileID = $container->get(FileHandler::class)->recordFileUpload($photoMetaData, 'deepLearningUnitPhoto', $deepLearningUnitPhotoID, 'filePath');

            if (empty($gibbonFileID)) {
                $partialFail = true;
            }
        }

        $photoIDs[] = str_pad($deepLearningUnitPhotoID, 12, '0', STR_PAD_LEFT);
    }

    // Remove photos that have been deleted from the filesystem
    $cleanupPhotos = $unitPhotoGateway->selectPhotosNotInList($unit['deepLearningUnitID'], $photoIDs)->fetchAll();
    foreach ($cleanupPhotos as $photo) {
        $unitPhotoGateway->delete($photo['deepLearningUnitPhotoID']);

        $photoPath = FileValidator::resolveStoredPath($session->get('absolutePath'), $photo['filePath'] ?? '');
        if ($photoPath !== null) {
            unlink($photoPath);
        }
    }

    // Update the tags
    $tags = array_unique(array_filter(array_merge(explode(',', $data['majors'] ?? ''), explode(',', $data['minors'] ?? ''))));
    foreach ($tags as $tag) {
        $unitTagGateway->insertAndUpdate(['tag' => $tag], ['tag' => $tag]);
    }

    $URL .= $partialFail
        ? "&return=warning1"
        : "&return=success0";

    header("Location: {$URL}");
}
