<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Task;
use App\Models\User;
use App\Models\Notification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class TaskController extends Controller
{
    public function index(Request $request)
    {
        try {
            $query = Task::query();
            
            // Load all relationships including assignedTo and pair programmer
            $query->with(['creator', 'assignedTo', 'assignees', 'pairProgrammer']);
            
            // Apply filters
            if ($request->has('status') && $request->status !== 'all') {
                $query->where('status', $request->status);
            }
            
            if ($request->has('assignee') && $request->assignee !== 'all') {
                $query->where(function($q) use ($request) {
                    $q->where('assigned_to', $request->assignee)
                      ->orWhereHas('assignees', function($subQ) use ($request) {
                          $subQ->where('user_id', $request->assignee);
                      });
                });
            }
            
            if ($request->has('search') && !empty($request->search)) {
                $query->where(function($q) use ($request) {
                    $q->where('title', 'like', '%' . $request->search . '%')
                      ->orWhere('description', 'like', '%' . $request->search . '%');
                });
            }
            
            $tasks = $query->orderBy('created_at', 'desc')->get();
            
            $formattedTasks = $tasks->map(function ($task) {
                $taskData = [
                    'id' => $task->id,
                    'title' => $task->title,
                    'description' => $task->description,
                    'status' => $task->status,
                    'priority' => $task->priority,
                    'due_date' => $task->due_date ? $task->due_date->format('Y-m-d') : null,
                    'time_estimate' => $task->time_estimate,
                    'story_points' => $task->story_points,
                    'assigned_to' => $task->assigned_to,
                    'assigned_to_name' => $task->assignedTo ? $task->assignedTo->name : null,
                    'pair_programmer_id' => $task->pair_programmer_id,
                    'pair_programmer_name' => $task->pairProgrammer ? $task->pairProgrammer->name : null,
                    'created_at' => $task->created_at,
                    'updated_at' => $task->updated_at,
                    'is_overdue' => $task->due_date && $task->due_date->isPast() && $task->status !== 'Completed'
                ];
                
                // Add creator info
                if ($task->creator) {
                    $taskData['created_by'] = $task->creator->name;
                }
                
                // Add assigned_to user object
                if ($task->assignedTo) {
                    $taskData['assigned_to_user'] = [
                        'id' => $task->assignedTo->id,
                        'name' => $task->assignedTo->name,
                        'email' => $task->assignedTo->email
                    ];
                }
                
                // Add assignees (additional team members)
                $taskData['assignees'] = $task->assignees->map(function($user) {
                    return [
                        'id' => $user->id,
                        'name' => $user->name,
                        'email' => $user->email
                    ];
                });
                
                // Add pair programmer info
                if ($task->pairProgrammer) {
                    $taskData['pair_programmer'] = [
                        'id' => $task->pairProgrammer->id,
                        'name' => $task->pairProgrammer->name,
                        'email' => $task->pairProgrammer->email
                    ];
                } else {
                    $taskData['pair_programmer'] = null;
                }
                
                return $taskData;
            });
            
            return response()->json([
                'success' => true,
                'data' => $formattedTasks
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch tasks',
                'error' => $e->getMessage()
            ], 500);
        }
    }
    
    public function store(Request $request)
    {
        try {
            // Validate the request
            $validated = $request->validate([
                'title' => 'required|string|max:255',
                'description' => 'nullable|string',
                'priority' => 'nullable|string|in:Low,Medium,High,Critical',
                'due_date' => 'nullable|date',
                'time_estimate' => 'nullable|numeric|min:0',
                'story_points' => 'nullable|integer|min:0',
                'status' => 'nullable|string|in:New,Open,In Progress,Completed',
                'assigned_to' => 'nullable|exists:users,id', // Changed to nullable
                'assignees' => 'nullable|array',
                'assignees.*' => 'exists:users,id',
                'pair_programmer_id' => 'nullable|exists:users,id',
            ]);

            // Get authenticated user ID or use a default
            $userId = auth()->id() ?? 1;

            // If assigned_to is not provided but assignees are, use the first assignee
            $assignedTo = $request->assigned_to;
            if (!$assignedTo && $request->has('assignees') && is_array($request->assignees) && count($request->assignees) > 0) {
                $assignedTo = $request->assignees[0];
            }

            // Create task
            $task = Task::create([
                'title' => $request->title,
                'description' => $request->description,
                'status' => $request->status ?? 'New',
                'priority' => $request->priority ?? 'Medium',
                'due_date' => $request->due_date,
                'time_estimate' => $request->time_estimate,
                'story_points' => $request->story_points,
                'assigned_to' => $assignedTo,
                'pair_programmer_id' => $request->pair_programmer_id,
                'created_by' => $userId
            ]);

            // Attach additional assignees if provided
            if ($request->has('assignees') && is_array($request->assignees)) {
                $task->assignees()->attach($request->assignees);

                // Create a notification for each assignee
                foreach ($request->assignees as $assigneeId) {
                    Notification::create([
                        'user_id' => $assigneeId,
                        'type' => 'task_assigned',
                        'title' => 'New Task Assigned',
                        'message' => "You have been assigned to task: {$task->title}"
                    ]);
                }
            }

            // Notify the primary assigned user (if different from assignees)
            if ($assignedTo && (!$request->has('assignees') || !in_array($assignedTo, $request->assignees ?? []))) {
                Notification::create([
                    'user_id' => $assignedTo,
                    'type' => 'task_assigned',
                    'title' => 'New Task Assigned',
                    'message' => "You have been assigned as primary owner of task: {$task->title}"
                ]);
            }

            // Notify pair programmer
            if ($request->pair_programmer_id) {
                Notification::create([
                    'user_id' => $request->pair_programmer_id,
                    'type' => 'pair_programming',
                    'title' => 'Pair Programming Assignment',
                    'message' => "You have been assigned as pair programmer for: {$task->title}"
                ]);
            }

            $task->load(['creator', 'assignedTo', 'assignees', 'pairProgrammer']);

            return response()->json([
                'success' => true,
                'message' => 'Task created successfully',
                'data' => $task
            ], 201);

        } catch (\Illuminate\Validation\ValidationException $e) {
            \Log::error('Task validation failed: ' . json_encode($e->errors()));
            return response()->json([
                'success' => false,
                'message' => 'Validation failed',
                'errors' => $e->errors()
            ], 422);
        } catch (\Exception $e) {
            \Log::error('Task creation failed: ' . $e->getMessage());
            \Log::error('Stack trace: ' . $e->getTraceAsString());
            return response()->json([
                'success' => false,
                'message' => 'Failed to create task',
                'error' => $e->getMessage()
            ], 500);
        }
    }
    
    public function show($id)
    {
        try {
            $task = Task::with(['creator', 'assignedTo', 'assignees', 'pairProgrammer'])->findOrFail($id);
            
            $taskData = [
                'id' => $task->id,
                'title' => $task->title,
                'description' => $task->description,
                'status' => $task->status,
                'priority' => $task->priority,
                'due_date' => $task->due_date ? $task->due_date->format('Y-m-d') : null,
                'time_estimate' => $task->time_estimate,
                'story_points' => $task->story_points,
                'assigned_to' => $task->assigned_to,
                'assigned_to_name' => $task->assignedTo ? $task->assignedTo->name : null,
                'pair_programmer_id' => $task->pair_programmer_id,
                'pair_programmer_name' => $task->pairProgrammer ? $task->pairProgrammer->name : null,
                'created_at' => $task->created_at,
                'updated_at' => $task->updated_at
            ];
            
            // Add assigned_to user object
            if ($task->assignedTo) {
                $taskData['assigned_to_user'] = [
                    'id' => $task->assignedTo->id,
                    'name' => $task->assignedTo->name,
                    'email' => $task->assignedTo->email
                ];
            }
            
            // Add assignees
            $taskData['assignees'] = $task->assignees->map(function($user) {
                return [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email
                ];
            });
            
            // Add pair programmer
            if ($task->pairProgrammer) {
                $taskData['pair_programmer'] = [
                    'id' => $task->pairProgrammer->id,
                    'name' => $task->pairProgrammer->name,
                    'email' => $task->pairProgrammer->email
                ];
            }
            
            return response()->json([
                'success' => true,
                'data' => $taskData
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Task not found',
                'error' => $e->getMessage()
            ], 404);
        }
    }
    
    public function update(Request $request, $id)
    {
        try {
            $task = Task::findOrFail($id);
            
            $validator = Validator::make($request->all(), [
                'title' => 'sometimes|required|string|max:255',
                'description' => 'nullable|string',
                'status' => 'sometimes|required|in:New,Open,In Progress,Completed',
                'priority' => 'nullable|in:Low,Medium,High,Critical',
                'due_date' => 'nullable|date',
                'time_estimate' => 'nullable|numeric|min:0.5',
                'story_points' => 'nullable|integer|min:0',
                'assigned_to' => 'nullable|exists:users,id',
                'assignees' => 'nullable|array',
                'assignees.*' => 'integer|exists:users,id',
                'pair_programmer_id' => 'nullable|integer|exists:users,id'
            ]);
            
            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Validation failed',
                    'errors' => $validator->errors()
                ], 422);
            }
            
            // Update task fields
            $updateData = $request->only([
                'title', 'description', 'status', 'priority', 
                'due_date', 'time_estimate', 'story_points', 
                'assigned_to', 'pair_programmer_id'
            ]);
            
            $task->update($updateData);
            
            // Update assignees if provided
            if ($request->has('assignees')) {
                $task->assignees()->sync($request->assignees);
            }
            
            $task->load(['creator', 'assignedTo', 'assignees', 'pairProgrammer']);
            
            return response()->json([
                'success' => true,
                'message' => 'Task updated successfully',
                'data' => $task
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to update task',
                'error' => $e->getMessage()
            ], 500);
        }
    }
    
    public function destroy($id)
    {
        try {
            $task = Task::findOrFail($id);
            $task->delete();
            
            return response()->json([
                'success' => true,
                'message' => 'Task deleted successfully'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to delete task',
                'error' => $e->getMessage()
            ], 500);
        }
    }
    
    public function myTasks(Request $request)
    {
        try {
            $user = auth()->user();
            
            $query = Task::query();
            
            // Filter tasks for the current user
            $query->where(function($q) use ($user) {
                $q->where('created_by', $user->id)
                  ->orWhere('assigned_to', $user->id)
                  ->orWhereHas('assignees', function($subQ) use ($user) {
                      $subQ->where('user_id', $user->id);
                  })
                  ->orWhere('pair_programmer_id', $user->id);
            });
            
            $query->with(['creator', 'assignedTo', 'assignees', 'pairProgrammer']);
            
            $tasks = $query->orderBy('created_at', 'desc')->get();
            
            $formattedTasks = $tasks->map(function ($task) {
                $taskData = [
                    'id' => $task->id,
                    'title' => $task->title,
                    'description' => $task->description,
                    'status' => $task->status ?? 'new',
                    'priority' => $task->priority,
                    'due_date' => $task->due_date ? $task->due_date->format('Y-m-d') : null,
                    'story_points' => $task->story_points,
                    'assigned_to_name' => $task->assignedTo ? $task->assignedTo->name : null,
                    'pair_programmer_name' => $task->pairProgrammer ? $task->pairProgrammer->name : null,
                    'created_at' => $task->created_at ? $task->created_at->format('M j, Y') : null,
                    'updated_at' => $task->updated_at ? $task->updated_at->diffForHumans() : null,
                    'is_overdue' => $task->is_overdue
                ];
                
                // Add assignees
                $taskData['assignees'] = $task->assignees->map(function($user) {
                    return [
                        'id' => $user->id,
                        'name' => $user->name,
                        'email' => $user->email ?? ''
                    ];
                });
                
                // Add pair programmer
                if ($task->pairProgrammer) {
                    $taskData['pair_programmer'] = [
                        'id' => $task->pairProgrammer->id,
                        'name' => $task->pairProgrammer->name,
                        'email' => $task->pairProgrammer->email
                    ];
                }
                
                return $taskData;
            });
            
            return response()->json([
                'success' => true,
                'data' => $formattedTasks
            ]);
            
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch my tasks',
                'error' => $e->getMessage()
            ], 500);
        }
    }
}